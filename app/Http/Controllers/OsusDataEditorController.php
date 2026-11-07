<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\DataEditor;
use App\Support\Osus\Grid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * OSUS Data Editor: upload a spreadsheet, correct cells in place, delete rows
 * (they wait in a deleted list until restored or cleared) and download the
 * result. A file is a task its holder can leave and resume; the work is kept
 * in the task, not the session.
 */
class OsusDataEditorController extends Controller
{
    use HoldsOsusTasks;

    private const PER_PAGE = 50;

    private function module(): string
    {
        return DataEditor::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.data-editor.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', DataEditor::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'row_count' => $task->row_count,
                'deleted_count' => count($task->payload['deleted'] ?? []),
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/DataEditor/Index', ['tasks' => $tasks]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480']]);

        $file = $request->file('file');
        $read = Grid::table($file->getRealPath(), $file->getClientOriginalName(), DataEditor::MAX_ROWS);

        if (! $read['ok']) {
            return back()->withErrors(['file' => $read['error']]);
        }

        $key = 'u_'.Str::lower(Str::random(16));
        $path = $file->storeAs('osus/'.DataEditor::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));
        $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        OsusTaskUpload::create(['upload_key' => $key, 'module' => DataEditor::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);

        $task = OsusTask::create([
            'task_key' => DataEditor::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => DataEditor::MODULE,
            'label' => Str::limit($name, 80, ''),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($read['data']),
            'payload' => ['upload_key' => $key, 'filename' => $name, 'headers' => $read['headers'], 'data' => $read['data'], 'deleted' => []],
        ]);

        AuditLog::record('osus.data_editor.uploaded', $task, after: ['rows' => $task->row_count]);

        return to_route('osus.data-editor.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        $payload = $task->payload;
        $search = trim((string) $request->query('search', ''));

        return Inertia::render('Osus/DataEditor/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'headers' => $payload['headers'],
            'rows' => $this->page(DataEditor::find($payload['data'], $search), $request, fn (array $cells, int $index) => ['index' => $index, 'cells' => $cells]),
            'total_rows' => count($payload['data']),
            'deleted_count' => count($payload['deleted']),
            'search' => $search,
        ]);
    }

    public function deleted(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $payload = $task->payload;

        return Inertia::render('Osus/DataEditor/Deleted', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'headers' => $payload['headers'],
            'rows' => $this->page($payload['deleted'], $request, fn (array $entry, int $index) => ['index' => $index, 'cells' => $entry['row'], 'deleted_at' => $entry['deleted_at']]),
            'deleted_count' => count($payload['deleted']),
        ]);
    }

    public function save(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $data = $request->validate([
            'cells' => ['required', 'array', 'max:5000'],
            'cells.*.row' => ['required', 'integer', 'min:0'],
            'cells.*.column' => ['required', 'integer', 'min:0'],
            'cells.*.value' => ['nullable', 'string', 'max:2000'],
        ]);

        $payload = $task->payload;

        if (! Grid::applyEdits($payload['data'], count($payload['headers']), $data['cells'])) {
            return back()->withErrors(['cells' => 'A changed cell is outside the file.']);
        }

        $task->update(['payload' => $payload]);
        AuditLog::record('osus.data_editor.edited', $task, after: ['cells' => count($data['cells'])]);

        return back()->with('status', 'Changes saved.');
    }

    public function deleteRows(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $places = $request->validate(['rows' => ['required', 'array', 'min:1'], 'rows.*' => ['integer', 'min:0']])['rows'];
        $payload = $task->payload;
        $result = DataEditor::remove($payload['data'], $payload['deleted'], $places, now()->toDateTimeString());

        if ($result === null) {
            return back()->withErrors(['rows' => 'A chosen row is not in the file. Reload the page.']);
        }

        $task->update(['row_count' => count($result['data']), 'payload' => [...$payload, ...$result]]);
        AuditLog::record('osus.data_editor.rows_deleted', $task, after: ['rows' => count(array_unique($places))]);

        return back()->with('status', count(array_unique($places)).' row(s) deleted. You can restore them from the deleted list.');
    }

    public function restoreRows(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $places = $request->validate(['rows' => ['required', 'array', 'min:1'], 'rows.*' => ['integer', 'min:0']])['rows'];
        $payload = $task->payload;
        $result = DataEditor::restore($payload['data'], $payload['deleted'], $places);

        if ($result === null) {
            return back()->withErrors(['rows' => 'A chosen row is not in the deleted list. Reload the page.']);
        }

        $task->update(['row_count' => count($result['data']), 'payload' => [...$payload, ...$result]]);
        AuditLog::record('osus.data_editor.rows_restored', $task, after: ['rows' => count(array_unique($places))]);

        return back()->with('status', count(array_unique($places)).' row(s) restored at the end of the file.');
    }

    public function clearDeleted(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $payload = $task->payload;
        AuditLog::record('osus.data_editor.deleted_cleared', $task, before: ['rows' => count($payload['deleted'])]);
        $task->update(['payload' => [...$payload, 'deleted' => []]]);

        return to_route('osus.data-editor.show', $task)->with('status', 'The deleted list was cleared.');
    }

    public function rename(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $task->update($request->validate(['label' => ['required', 'string', 'max:80']]));

        return back()->with('status', 'Task renamed.');
    }

    public function download(Request $request, OsusTask $task): BinaryFileResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $payload = $task->payload;
        AuditLog::record('osus.data_editor.downloaded', $task, after: ['rows' => count($payload['data'])]);

        return response()->download(Grid::workbook($payload['headers'], $payload['data']), Str::slug($payload['filename'], '_').'_edited.xlsx')->deleteFileAfterSend();
    }

    public function downloadDeleted(Request $request, OsusTask $task): BinaryFileResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $payload = $task->payload;
        AuditLog::record('osus.data_editor.deleted_downloaded', $task, after: ['rows' => count($payload['deleted'])]);

        return response()->download(Grid::workbook($payload['headers'], array_column($payload['deleted'], 'row')), Str::slug($payload['filename'], '_').'_deleted.xlsx')->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        if ($upload = OsusTaskUpload::where('upload_key', $task->payload['upload_key'] ?? '')->first()) {
            Storage::delete($upload->path);
            $upload->delete();
        }

        AuditLog::record('osus.data_editor.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.data-editor.index')->with('status', 'Task deleted.');
    }

    /**
     * One page of rows, each shaped by `$shape(row, its place in the file)`.
     *
     * @param  array<int, mixed>  $rows  keyed by place
     */
    private function page(array $rows, Request $request, callable $shape): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('page', 1));
        $slice = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true);

        return (new LengthAwarePaginator(
            array_values(array_map($shape, $slice, array_keys($slice))),
            count($rows),
            self::PER_PAGE,
            $page,
            ['path' => $request->url()],
        ))->withQueryString();
    }
}
