<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\ExcelMerger;
use App\Support\Osus\Grid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * OSUS Excel Merger: join the rows of several spreadsheets that share a
 * header into one workbook. A merge is a task that keeps its files, so its
 * holder can add or remove a file later and download again. The merged rows
 * are rebuilt from the files on each download, not stored.
 */
class OsusExcelMergerController extends Controller
{
    use HoldsOsusTasks;

    private function module(): string
    {
        return ExcelMerger::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.excel-merger.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', ExcelMerger::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'row_count' => $task->row_count,
                'file_count' => count($task->payload['files'] ?? []),
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/ExcelMerger/Index', ['tasks' => $tasks, 'max_files' => ExcelMerger::MAX_FILES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:2', 'max:'.ExcelMerger::MAX_FILES],
            'files.*' => ['file', 'max:20480'],
        ]);

        $files = $request->file('files');

        try {
            $merged = ExcelMerger::merge(array_map(fn (UploadedFile $file) => ['name' => $file->getClientOriginalName(), 'path' => $file->getRealPath()], $files));
        } catch (RuntimeException $e) {
            return back()->withErrors(['files' => $e->getMessage()]);
        }

        $task = OsusTask::create([
            'task_key' => ExcelMerger::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => ExcelMerger::MODULE,
            'label' => 'Merge '.now()->format('M j Y H:i'),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($merged['data']),
            'payload' => ['files' => $this->keep($files, $request), 'stats' => $merged['stats']],
        ]);

        AuditLog::record('osus.excel_merger.created', $task, after: ['files' => count($files), 'rows' => $task->row_count]);

        return to_route('osus.excel-merger.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        return Inertia::render('Osus/ExcelMerger/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'files' => $this->filesWithStats($task),
            'total_rows' => $task->row_count,
            'max_files' => ExcelMerger::MAX_FILES,
        ]);
    }

    public function addFiles(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.ExcelMerger::MAX_FILES],
            'files.*' => ['file', 'max:20480'],
        ]);

        if (count($task->payload['files']) + count($request->file('files')) > ExcelMerger::MAX_FILES) {
            return back()->withErrors(['files' => 'A merge can have at most '.ExcelMerger::MAX_FILES.' files.']);
        }

        $kept = $this->keep($request->file('files'), $request);

        if (! $this->refresh($task, [...$task->payload['files'], ...$kept], $error)) {
            $this->discard($kept);

            return back()->withErrors(['files' => $error]);
        }

        AuditLog::record('osus.excel_merger.files_added', $task, after: ['added' => count($kept)]);

        return back()->with('status', 'Files added.');
    }

    public function removeFile(Request $request, OsusTask $task, string $uploadKey): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $files = $task->payload['files'];
        $remaining = array_values(array_filter($files, fn (array $file) => $file['upload_key'] !== $uploadKey));

        abort_if(count($remaining) === count($files), 404);

        if (count($remaining) < 2) {
            return back()->withErrors(['files' => 'A merge needs at least two files.']);
        }

        if (! $this->refresh($task, $remaining, $error)) {
            return back()->withErrors(['files' => $error]);
        }

        $this->discard(array_values(array_filter($files, fn (array $file) => $file['upload_key'] === $uploadKey)));
        AuditLog::record('osus.excel_merger.file_removed', $task);

        return back()->with('status', 'File removed.');
    }

    public function rename(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $task->update($request->validate(['label' => ['required', 'string', 'max:80']]));

        return back()->with('status', 'Task renamed.');
    }

    public function download(Request $request, OsusTask $task): BinaryFileResponse|RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        try {
            $merged = ExcelMerger::merge($this->paths($task->payload['files']));
        } catch (RuntimeException $e) {
            return back()->withErrors(['files' => $e->getMessage()]);
        }

        AuditLog::record('osus.excel_merger.downloaded', $task, after: ['rows' => count($merged['data'])]);

        return response()->download(Grid::workbook($merged['headers'], $merged['data']), 'merged_'.now()->format('Ymd_His').'.xlsx')->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $this->discard($task->payload['files']);
        AuditLog::record('osus.excel_merger.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.excel-merger.index')->with('status', 'Task deleted.');
    }

    /**
     * Stores the uploaded files on the private disk.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{upload_key: string, name: string}>
     */
    private function keep(array $files, Request $request): array
    {
        $kept = [];

        foreach ($files as $file) {
            $key = 'u_'.Str::lower(Str::random(16));
            $path = $file->storeAs('osus/'.ExcelMerger::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));

            OsusTaskUpload::create(['upload_key' => $key, 'module' => ExcelMerger::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);
            $kept[] = ['upload_key' => $key, 'name' => $file->getClientOriginalName()];
        }

        return $kept;
    }

    /**
     * Deletes stored files and their records.
     *
     * @param  list<array{upload_key: string, name: string}>  $files
     */
    private function discard(array $files): void
    {
        foreach (OsusTaskUpload::whereIn('upload_key', array_column($files, 'upload_key'))->get() as $upload) {
            Storage::delete($upload->path);
            $upload->delete();
        }
    }

    /**
     * Merges the given files and, if that works, makes them the task's files.
     *
     * @param  list<array{upload_key: string, name: string}>  $files
     */
    private function refresh(OsusTask $task, array $files, ?string &$error = null): bool
    {
        try {
            $merged = ExcelMerger::merge($this->paths($files));
        } catch (RuntimeException $e) {
            $error = $e->getMessage();

            return false;
        }

        $task->update(['row_count' => count($merged['data']), 'payload' => ['files' => $files, 'stats' => $merged['stats']]]);

        return true;
    }

    /**
     * The stored files in order, as the merger reads them.
     *
     * @param  list<array{upload_key: string, name: string}>  $files
     * @return list<array{name: string, path: string}>
     */
    private function paths(array $files): array
    {
        $uploads = OsusTaskUpload::whereIn('upload_key', array_column($files, 'upload_key'))->get()->keyBy('upload_key');

        return array_map(function (array $file) use ($uploads) {
            $upload = $uploads->get($file['upload_key']);

            if ($upload === null || ! Storage::exists($upload->path)) {
                throw new RuntimeException('"'.$file['name'].'" is no longer stored. Remove it and add it again.');
            }

            return ['name' => $file['name'], 'path' => Storage::path($upload->path)];
        }, $files);
    }

    /**
     * Each file with how it took part in the last merge.
     *
     * @return list<array{upload_key: string, name: string, rows: int, ok: bool, note: string}>
     */
    private function filesWithStats(OsusTask $task): array
    {
        $stats = $task->payload['stats'] ?? [];

        return array_map(fn (array $file, int $index) => [
            'upload_key' => $file['upload_key'],
            'name' => $file['name'],
            'rows' => $stats[$index]['rows'] ?? 0,
            'ok' => $stats[$index]['ok'] ?? true,
            'note' => $stats[$index]['note'] ?? '',
        ], $task->payload['files'], array_keys($task->payload['files']));
    }
}
