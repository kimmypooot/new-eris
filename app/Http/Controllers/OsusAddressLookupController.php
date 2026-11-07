<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\AddressLookup;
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
 * OSUS Address Lookup: add an Address column to a subset file by finding each
 * name in a master file. A lookup is a task that keeps both files, so its
 * holder can change the column choices and download again. The result is
 * rebuilt from the files on each download, not stored.
 */
class OsusAddressLookupController extends Controller
{
    use HoldsOsusTasks;

    private function module(): string
    {
        return AddressLookup::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.address-lookup.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', AddressLookup::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'row_count' => $task->row_count,
                'matched' => $task->payload['stats']['matched'] ?? 0,
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/AddressLookup/Index', ['tasks' => $tasks]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'master_file' => ['required', 'file', 'max:20480'],
            'subset_file' => ['required', 'file', 'max:20480'],
            ...$this->columnRules(),
        ]);

        $master = $request->file('master_file');
        $subset = $request->file('subset_file');
        $columns = $this->columns($request);

        try {
            $result = AddressLookup::run(
                ['path' => $master->getRealPath(), 'name' => $master->getClientOriginalName()],
                ['path' => $subset->getRealPath(), 'name' => $subset->getClientOriginalName()],
                $columns,
            );
        } catch (RuntimeException $e) {
            return back()->withErrors(['master_file' => $e->getMessage()]);
        }

        $task = OsusTask::create([
            'task_key' => AddressLookup::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => AddressLookup::MODULE,
            'label' => Str::limit(pathinfo($subset->getClientOriginalName(), PATHINFO_FILENAME).' lookup', 80, ''),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($result['data']),
            'payload' => [
                'master' => $this->keep($master, $request),
                'subset' => $this->keep($subset, $request),
                'columns' => $columns,
                'stats' => ['matched' => $result['matched'], 'unmatched' => $result['unmatched']],
            ],
        ]);

        AuditLog::record('osus.address_lookup.created', $task, after: ['rows' => $task->row_count, 'matched' => $result['matched']]);

        return to_route('osus.address-lookup.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        $payload = $task->payload;

        return Inertia::render('Osus/AddressLookup/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'files' => ['master' => $payload['master']['name'], 'subset' => $payload['subset']['name']],
            'columns' => $payload['columns'],
            'stats' => [...$payload['stats'], 'total' => $task->row_count],
        ]);
    }

    public function updateColumns(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $request->validate($this->columnRules());
        $columns = $this->columns($request);

        try {
            $result = $this->run($task->payload, $columns);
        } catch (RuntimeException $e) {
            return back()->withErrors(['columns' => $e->getMessage()]);
        }

        $task->update([
            'row_count' => count($result['data']),
            'payload' => [...$task->payload, 'columns' => $columns, 'stats' => ['matched' => $result['matched'], 'unmatched' => $result['unmatched']]],
        ]);

        return back()->with('status', 'Matched again with the new columns.');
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
            $result = $this->run($task->payload, $task->payload['columns']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['columns' => $e->getMessage()]);
        }

        AuditLog::record('osus.address_lookup.downloaded', $task, after: ['rows' => count($result['data'])]);

        $name = Str::slug(pathinfo($task->payload['subset']['name'], PATHINFO_FILENAME), '_');

        return response()->download(Grid::workbook($result['headers'], $result['data']), $name.'_with_address.xlsx')->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        foreach (OsusTaskUpload::whereIn('upload_key', [$task->payload['master']['upload_key'], $task->payload['subset']['upload_key']])->get() as $upload) {
            Storage::delete($upload->path);
            $upload->delete();
        }

        AuditLog::record('osus.address_lookup.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.address-lookup.index')->with('status', 'Task deleted.');
    }

    /**
     * @return array<string, list<string>>
     */
    private function columnRules(): array
    {
        return [
            'master_name' => ['nullable', 'string', 'max:100'],
            'master_address' => ['nullable', 'string', 'max:100'],
            'subset_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array{master_name: string, master_address: string, subset_name: string}
     */
    private function columns(Request $request): array
    {
        return [
            'master_name' => trim((string) $request->input('master_name')),
            'master_address' => trim((string) $request->input('master_address')),
            'subset_name' => trim((string) $request->input('subset_name')),
        ];
    }

    /**
     * Stores an uploaded file on the private disk.
     *
     * @return array{upload_key: string, name: string}
     */
    private function keep(UploadedFile $file, Request $request): array
    {
        $key = 'u_'.Str::lower(Str::random(16));
        $path = $file->storeAs('osus/'.AddressLookup::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));

        OsusTaskUpload::create(['upload_key' => $key, 'module' => AddressLookup::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);

        return ['upload_key' => $key, 'name' => $file->getClientOriginalName()];
    }

    /**
     * Runs the lookup on the task's stored files.
     *
     * @param  array<string, mixed>  $payload
     * @param  array{master_name: string, master_address: string, subset_name: string}  $columns
     * @return array{headers: list<string>, data: list<list<string>>, matched: int, unmatched: int}
     *
     * @throws RuntimeException
     */
    private function run(array $payload, array $columns): array
    {
        $paths = [];

        foreach (['master', 'subset'] as $which) {
            $upload = OsusTaskUpload::where('upload_key', $payload[$which]['upload_key'])->first();

            if ($upload === null || ! Storage::exists($upload->path)) {
                throw new RuntimeException('The '.$which.' file is no longer stored. Start a new lookup.');
            }

            $paths[$which] = ['path' => Storage::path($upload->path), 'name' => $payload[$which]['name']];
        }

        return AddressLookup::run($paths['master'], $paths['subset'], $columns);
    }
}
