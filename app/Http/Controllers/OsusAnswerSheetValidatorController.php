<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HoldsOsusTasks;
use App\Models\AuditLog;
use App\Models\OsusTask;
use App\Models\OsusTaskUpload;
use App\Support\Osus\AnswerSheetValidator;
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
 * OSUS Answer Sheet Validator: check that ADF and EDQ together hold the
 * expected number of digits and that AnsNo has the expected length, correct
 * AnsNo values in place (the original is kept), and download the result as
 * an audit file or a processed file.
 */
class OsusAnswerSheetValidatorController extends Controller
{
    use HoldsOsusTasks;

    private const PER_PAGE = 25;

    private function module(): string
    {
        return AnswerSheetValidator::MODULE;
    }

    private function indexRoute(): string
    {
        return 'osus.answer-sheet-validator.index';
    }

    public function index(Request $request): Response
    {
        $user = $request->user();

        $tasks = OsusTask::query()
            ->where('module', AnswerSheetValidator::MODULE)
            ->with(['permissionOwner:id,name', 'editor:id,name'])
            ->latest('updated_at')
            ->get()
            ->map(fn (OsusTask $task) => [
                'id' => $task->id,
                'label' => $task->label,
                'row_count' => $task->row_count,
                'edited_count' => count($task->payload['edits'] ?? []),
                'holder' => ($task->permissionOwner ?? $task->editor)?->name,
                'mine' => $task->ownerId() === null || $task->ownerId() === $user->id,
                'updated_at' => $task->updated_at->toIso8601String(),
            ]);

        return Inertia::render('Osus/AnswerSheetValidator/Index', ['tasks' => $tasks]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'total_items' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'ansno_digits' => ['nullable', 'integer', 'min:0', 'max:50'],
            'col_adf' => ['nullable', 'string', 'max:100'],
            'col_edq' => ['nullable', 'string', 'max:100'],
            'col_ansno' => ['nullable', 'string', 'max:100'],
        ]);

        $file = $request->file('file');
        $read = Grid::table($file->getRealPath(), $file->getClientOriginalName(), AnswerSheetValidator::MAX_ROWS);

        if (! $read['ok']) {
            return back()->withErrors(['file' => $read['error']]);
        }

        $names = [
            'adf' => trim($data['col_adf'] ?? '') ?: 'ADF',
            'edq' => trim($data['col_edq'] ?? '') ?: 'EDQ',
            'ansno' => trim($data['col_ansno'] ?? '') ?: 'AnsNo',
        ];
        $columns = AnswerSheetValidator::columns($read['headers'], $names['adf'], $names['edq'], $names['ansno']);
        $missing = array_keys(array_filter($columns, fn ($place) => $place === null));

        if ($missing !== []) {
            return back()->withErrors(['file' => 'Column(s) not found in the file: '.implode(', ', array_map(fn ($key) => $names[$key], $missing)).'. Give the right names under Column names.']);
        }

        $key = 'u_'.Str::lower(Str::random(16));
        $path = $file->storeAs('osus/'.AnswerSheetValidator::MODULE, $key.'.'.strtolower($file->getClientOriginalExtension()));
        OsusTaskUpload::create(['upload_key' => $key, 'module' => AnswerSheetValidator::MODULE, 'filename' => $file->getClientOriginalName(), 'path' => $path, 'uploaded_by' => $request->user()->id]);

        $task = OsusTask::create([
            'task_key' => AnswerSheetValidator::MODULE.'_'.Str::lower(Str::random(16)),
            'module' => AnswerSheetValidator::MODULE,
            'label' => Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 80, ''),
            'stage' => 'working',
            'active' => true,
            'editor_id' => $request->user()->id,
            'permission_owner_id' => $request->user()->id,
            'uploader_id' => $request->user()->id,
            'row_count' => count($read['data']),
            'payload' => [
                'upload_key' => $key,
                'headers' => $read['headers'],
                'data' => $read['data'],
                'columns' => $names,
                'total_items' => (int) ($data['total_items'] ?? 0),
                'ansno_digits' => (int) ($data['ansno_digits'] ?? 0),
                'edits' => [],
            ],
        ]);

        AuditLog::record('osus.answer_sheet_validator.uploaded', $task, after: ['rows' => $task->row_count]);

        return to_route('osus.answer-sheet-validator.show', $task);
    }

    public function show(Request $request, OsusTask $task): Response|RedirectResponse
    {
        $this->belongsToTool($task);

        if ($locked = $this->claim($request->user(), $task)) {
            return $locked;
        }

        $payload = $task->payload;
        $result = AnswerSheetValidator::validate($payload['data'], $this->columns($payload), $payload['total_items'], $payload['ansno_digits'], $payload['edits']);

        return Inertia::render('Osus/AnswerSheetValidator/Show', [
            'task' => ['id' => $task->id, 'label' => $task->label],
            'settings' => ['total_items' => $payload['total_items'], 'ansno_digits' => $payload['ansno_digits']],
            'summary' => $result['summary'],
            'adf_failures' => $this->page($result['adf_failures'], $request, 'adf_page'),
            'ansno_rows' => $this->page($result['ansno_rows'], $request, 'ansno_page'),
        ]);
    }

    public function settings(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $data = $request->validate([
            'total_items' => ['required', 'integer', 'min:0', 'max:1000'],
            'ansno_digits' => ['required', 'integer', 'min:0', 'max:50'],
        ]);

        $task->update(['payload' => [...$task->payload, ...$data]]);

        return back()->with('status', 'Limits saved. The checks ran again.');
    }

    public function saveEdits(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $data = $request->validate([
            'edits' => ['required', 'array', 'max:5000'],
            'edits.*.row' => ['required', 'integer', 'min:0'],
            'edits.*.value' => ['nullable', 'string', 'max:200'],
        ]);

        $payload = $task->payload;
        $edits = AnswerSheetValidator::applyEdits($payload['data'], $this->columns($payload)['ansno'], $payload['edits'], $data['edits']);

        if ($edits === null) {
            return back()->withErrors(['edits' => 'A changed row is outside the file.']);
        }

        $task->update(['payload' => [...$payload, 'edits' => $edits]]);
        AuditLog::record('osus.answer_sheet_validator.edited', $task, after: ['rows' => count($data['edits'])]);

        return back()->with('status', 'Edits saved.');
    }

    public function rename(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        $task->update($request->validate(['label' => ['required', 'string', 'max:80']]));

        return back()->with('status', 'Task renamed.');
    }

    public function download(Request $request, OsusTask $task, string $kind): BinaryFileResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);
        abort_unless(in_array($kind, ['audit', 'processed'], true), 404);

        $payload = $task->payload;
        $export = AnswerSheetValidator::export($payload['headers'], $payload['data'], $this->columns($payload)['ansno'], $payload['edits'], $kind === 'audit');
        AuditLog::record('osus.answer_sheet_validator.downloaded', $task, after: ['kind' => $kind]);

        return response()->download(
            Grid::workbook($export['headers'], $export['data'], $export['edited']),
            Str::slug($task->label, '_').'_'.$kind.'_'.now()->format('Ymd_His').'.xlsx',
        )->deleteFileAfterSend();
    }

    public function destroy(Request $request, OsusTask $task): RedirectResponse
    {
        $this->belongsToTool($task);
        $this->authorizeHolder($request->user(), $task);

        if ($upload = OsusTaskUpload::where('upload_key', $task->payload['upload_key'] ?? '')->first()) {
            Storage::delete($upload->path);
            $upload->delete();
        }

        AuditLog::record('osus.answer_sheet_validator.deleted', $task, before: ['label' => $task->label]);
        $task->delete();

        return to_route('osus.answer-sheet-validator.index')->with('status', 'Task deleted.');
    }

    /**
     * The places of the three columns, which were all found at upload.
     *
     * @param  array<string, mixed>  $payload
     * @return array{adf: int, edq: int, ansno: int}
     */
    private function columns(array $payload): array
    {
        return AnswerSheetValidator::columns($payload['headers'], $payload['columns']['adf'], $payload['columns']['edq'], $payload['columns']['ansno']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function page(array $rows, Request $request, string $name): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query($name, 1));

        return (new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $page, ['path' => $request->url(), 'pageName' => $name]))->withQueryString();
    }
}
