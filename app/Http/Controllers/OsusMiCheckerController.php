<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\Grid;
use App\Support\Osus\MiChecker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * OSUS MI Checker: upload a spreadsheet with MName and MI columns, list the
 * rows whose middle initial does not agree with the middle name, fix them in
 * place and download the result. A file is a task its holder can leave and
 * resume; the work is kept in the task, not the session.
 */
class OsusMiCheckerController extends Controller
{
    use HoldsOsusTasks;

    private const PER_PAGE = 25;

    private function module(): string
    {
        return MiChecker::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.mi-checker.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', MiChecker::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'row_count' => $task->row_count,
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/MiChecker/Index', ['tasks' => $tasks]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480']]);

        $file = $request->file('file');
        $read = Grid::table($file->getRealPath(), $file->getClientOriginalName(), MiChecker::MAX_ROWS);

        if (! $read['ok']) {
            return back()->withErrors(['file' => $read['error']]);
        }

        $columns = MiChecker::columns($read['headers']);

        foreach (['mname' => 'MName', 'mi' => 'MI'] as $key => $label) {
            if ($columns[$key] === null) {
                return back()->withErrors(['file' => "The column {$label} is not in the file. Check the header row."]);
            }
        }

        $key = 'u_'.Str::lower(Str::random(16));
        $path = $file->storeAs('osus/'.MiChecker::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));
        $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        OsusTaskUpload::create(['upload_key' => $key, 'module' => MiChecker::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);

        $task = OsusTask::create([
            'task_key' => MiChecker::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => MiChecker::MODULE,
            'label' => Str::limit($name, 80, ''),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($read['data']),
            'payload' => ['upload_key' => $key, 'filename' => $name, 'headers' => $read['headers'], 'data' => $read['data']],
        ]);

        AuditLog::record('osus.mi_checker.uploaded', $task, after: ['rows' => $task->row_count]);

        return to_route('osus.mi-checker.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        $payload = $task->payload;
        $columns = MiChecker::columns($payload['headers']);
        $violations = MiChecker::violations($payload['data'], $columns['mname'], $columns['mi']);
        $page = max(1, (int) $request->query('page', 1));

        return Inertia::render('Osus/MiChecker/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'headers' => $payload['headers'],
            'mi_column' => $columns['mi'],
            'mname_column' => $columns['mname'],
            'total_rows' => count($payload['data']),
            'violation_count' => count($violations),
            'violations' => new LengthAwarePaginator(
                array_slice($violations, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
                count($violations),
                self::PER_PAGE,
                $page,
                ['path' => $request->url()],
            ),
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
        AuditLog::record('osus.mi_checker.edited', $task, after: ['cells' => count($data['cells'])]);

        return back()->with('status', 'Changes saved. The check ran again.');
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
        AuditLog::record('osus.mi_checker.downloaded', $task);

        return response()->download(Grid::workbook($payload['headers'], $payload['data']), Str::slug($payload['filename'], '_').'_edited.xlsx')->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        if ($upload = OsusTaskUpload::where('upload_key', $task->payload['upload_key'] ?? '')->first()) {
            Storage::delete($upload->path);
            $upload->delete();
        }

        AuditLog::record('osus.mi_checker.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.mi-checker.index')->with('status', 'Task deleted.');
    }
}
