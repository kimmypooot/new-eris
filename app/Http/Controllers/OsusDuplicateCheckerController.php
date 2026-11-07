<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\DuplicateChecker;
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
 * OSUS Duplicate Checker: upload a spreadsheet, pick a column, see the values
 * that repeat, correct cells in place and download the result. Each file is a
 * task that its holder can leave and resume; anyone else must ask for it
 * (OsusController). Unlike the legacy page, the work is not kept in the
 * session, so a second tab or a restart cannot lose edits.
 */
class OsusDuplicateCheckerController extends Controller
{
    use HoldsOsusTasks;

    private const GROUPS_PER_PAGE = 20;

    private function module(): string
    {
        return DuplicateChecker::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.duplicate-checker.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', DuplicateChecker::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'stage' => $task->stage,
                'row_count' => $task->row_count,
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/DuplicateChecker/Index', ['tasks' => $tasks]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480']]);

        $file = $request->file('file');
        $read = DuplicateChecker::read($file->getRealPath(), $file->getClientOriginalName());

        if (! $read['ok']) {
            return back()->withErrors(['file' => $read['error']]);
        }

        $key = 'u_'.Str::lower(Str::random(16));
        $path = $file->storeAs('osus/'.DuplicateChecker::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));
        $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        OsusTaskUpload::create(['upload_key' => $key, 'module' => DuplicateChecker::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);

        $task = OsusTask::create([
            'task_key' => DuplicateChecker::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => DuplicateChecker::MODULE,
            'label' => Str::limit($name, 80, ''),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($read['data']),
            'payload' => ['upload_key' => $key, 'filename' => $name, 'headers' => $read['headers'], 'data' => $read['data'], 'selected_column' => null],
        ]);

        AuditLog::record('osus.duplicate_checker.uploaded', $task, after: ['rows' => $task->row_count]);

        return to_route('osus.duplicate-checker.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        $payload = $task->payload;
        $column = $payload['selected_column'] ?? null;
        $columnIndex = $column === null ? false : array_search($column, $payload['headers'], true);
        $groups = $columnIndex === false ? [] : DuplicateChecker::groups($payload['data'], $columnIndex);
        $duplicateRows = array_sum(array_column($groups, 'count'));
        $page = max(1, (int) $request->query('page', 1));

        return Inertia::render('Osus/DuplicateChecker/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label, 'filename' => $payload['filename']],
            'headers' => $payload['headers'],
            'column' => $column,
            'total_rows' => count($payload['data']),
            'summary' => $columnIndex === false ? null : [
                'groups' => count($groups),
                'duplicate_rows' => $duplicateRows,
                'unique_rows' => count($payload['data']) - $duplicateRows,
            ],
            'groups' => new LengthAwarePaginator(
                array_slice($groups, ($page - 1) * self::GROUPS_PER_PAGE, self::GROUPS_PER_PAGE),
                count($groups),
                self::GROUPS_PER_PAGE,
                $page,
                ['path' => $request->url()],
            ),
        ]);
    }

    public function scan(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $payload = $task->payload;
        $data = $request->validate(['column' => ['required', 'string']]);

        if (! in_array($data['column'], $payload['headers'], true)) {
            return back()->withErrors(['column' => 'That column is not in the file. Names are case-sensitive.']);
        }

        $payload['selected_column'] = $data['column'];
        $task->update(['payload' => $payload]);

        return to_route('osus.duplicate-checker.show', $task);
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
        AuditLog::record('osus.duplicate_checker.edited', $task, after: ['cells' => count($data['cells'])]);

        return back()->with('status', 'Changes saved. The duplicate check ran again.');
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
        $path = Grid::workbook($payload['headers'], $payload['data']);
        AuditLog::record('osus.duplicate_checker.downloaded', $task);

        return response()->download($path, Str::slug($payload['filename'], '_').'_edited.xlsx')->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        if ($upload = OsusTaskUpload::where('upload_key', $task->payload['upload_key'] ?? '')->first()) {
            Storage::delete($upload->path);
            $upload->delete();
        }

        AuditLog::record('osus.duplicate_checker.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.duplicate-checker.index')->with('status', 'Task deleted.');
    }
}
