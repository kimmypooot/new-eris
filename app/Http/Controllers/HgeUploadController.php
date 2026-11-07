<?php

namespace App\Http\Controllers;

use App\Enums\UploadStatus;
use App\Http\Requests\HgeTemplateUploadRequest;
use App\Http\Requests\HgeUploadRequest;
use App\Jobs\ExtractUploadChunk;
use App\Jobs\ExtractUploadFallback;
use App\Models\AuditLog;
use App\Models\HgeDraft;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Support\Hge\Extraction\AiKeySlots;
use App\Support\Hge\Extraction\AiUsage;
use App\Support\Hge\Extraction\ExtractionProgress;
use App\Support\Hge\Extraction\FallbackRunner;
use App\Support\Hge\Extraction\OcrTools;
use App\Support\Hge\Reextraction;
use App\Support\Hge\TemplateSheet;
use App\Support\Hge\UploadMover;
use App\Support\Hge\UploadService;
use App\Support\Hge\UploadSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Upload Hon Grad List (HGE, admin only): take in a school's list and start
 * reading it. The endpoints answer in JSON because the page keeps its state
 * (duplicate confirmation, live progress) without reloading.
 */
class HgeUploadController extends Controller
{
    public function index(OcrTools $tools): Response
    {
        $slots = AiKeySlots::all();
        $geminiKeys = collect(AiKeySlots::usable())->where('provider', 'gemini')->count();
        $stats = AiUsage::geminiStats($geminiKeys);

        return Inertia::render('Hge/Upload/Index', [
            'schools' => HgeSchool::query()->where('status', 'active')->orderBy('school_name')->orderBy('campus')->get()
                ->map(fn (HgeSchool $school) => ['value' => $school->id, 'label' => trim($school->school_name.'-'.$school->campus, '-')]),
            'recent' => HgeUpload::query()->with('school')->latest('id')->limit(10)->get()->map(fn (HgeUpload $upload) => $this->summary($upload)),
            'ai' => [
                'slots' => collect($slots)->map(fn (array $slot) => collect($slot)->except('key')->all())->all(),
                'usable' => count(AiKeySlots::usable()) > 0,
                'gemini' => $stats + ['tier' => $stats['configured'] ? AiUsage::tier($stats['percent']) : null],
            ],
            'tools' => Cache::remember('hge:tools-status', 300, fn () => $tools->status()),
        ]);
    }

    public function store(HgeUploadRequest $request, UploadService $uploads): JsonResponse
    {
        $result = $uploads->storeList(
            $request->file('file'),
            $request->integer('school_id') ?: null,
            (string) $request->input('school_name'),
            $request->string('school_year')->toString(),
            $request->boolean('confirm_duplicate'),
            $request->user(),
        );

        if ($result['status'] === 'success') {
            AuditLog::record('hge.upload.created', $result['upload'], after: ['file' => $result['upload']->stored_filename]);
        }

        return $this->respond($result);
    }

    public function storeTemplate(HgeTemplateUploadRequest $request, UploadService $uploads): JsonResponse
    {
        $result = $uploads->storeTemplate($request->file('file'), $request->boolean('confirm_duplicate'), $request->user());

        if ($result['status'] === 'success') {
            AuditLog::record('hge.upload.template', $result['upload'], after: ['file' => $result['upload']->stored_filename, 'rows' => $result['rows']]);
            $result['message'] = "{$result['rows']} record(s) loaded from the template.";
        }

        return $this->respond($result);
    }

    /**
     * Starts reading an upload (a queued job). By default with AI, or
     * continuing one that stopped part-way from the page it stopped at; with
     * `mode=text` from the PDF's own text layer, or `mode=ocr` by OCR (text
     * layer first). The last two replace whatever was staged, once they succeed.
     */
    public function extract(Request $request, HgeUpload $upload, OcrTools $tools): JsonResponse
    {
        $mode = in_array($request->input('mode'), FallbackRunner::MODES, true) ? $request->input('mode') : 'ai';
        $isImage = in_array(strtolower(pathinfo($upload->stored_filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true);

        // Reading a list whose records are already saved is a re-extraction: it must be asked for
        // on purpose, and nothing saved changes until the new review is saved.
        if ($upload->extraction_status === UploadStatus::Reviewed && ! $request->boolean('reextract')) {
            return $this->refuse('This upload has already been reviewed and saved.');
        }

        if (str_ends_with($upload->stored_filename, '.xlsx')) {
            return $this->refuse('A template upload is loaded as soon as it is uploaded; there is nothing to extract.');
        }

        if ($mode === 'ai' && AiKeySlots::usable() === []) {
            return $this->refuse('No AI key is set. Add one in the server settings (HGE_AI_KEY_n), or read the list with text or OCR.');
        }

        if ($mode === 'text' && $isImage) {
            return $this->refuse('A photo has no text layer to read. Use OCR instead.');
        }

        if ($mode === 'ocr' && ($missing = $tools->missingFor($isImage)) !== []) {
            return $this->refuse('OCR needs '.implode(' and ', array_map('ucfirst', $missing)).', which '.(count($missing) > 1 ? 'are' : 'is').' not installed on the server.');
        }

        if (ExtractionProgress::isRunning($upload->id)) {
            return $this->refuse('This upload is already being read.', 409);
        }

        $continuing = $mode === 'ai' && $request->boolean('continue') && $this->canContinue($upload);

        ExtractionProgress::running($upload->id, 1, 'Waiting for a worker…');
        $mode === 'ai'
            ? ExtractUploadChunk::dispatch($upload->id, $continuing, $request->user()->id)
            : ExtractUploadFallback::dispatch($upload->id, $mode, $request->user()->id);
        AuditLog::record('hge.extraction.started', $upload, after: ['mode' => $mode, 'continue' => $continuing]);

        return response()->json(['status' => 'started']);
    }

    /**
     * Moves a list filed under the wrong campus to another campus of the same school.
     */
    public function changeCampus(Request $request, HgeUpload $upload, UploadMover $mover): RedirectResponse
    {
        $result = $mover->changeCampus($upload->load('school'), $request->validate(['school_id' => ['required', 'integer']])['school_id']);

        return $this->moved($upload, $result, 'hge.upload.campus_changed');
    }

    /**
     * Moves a list filed under the wrong school to any other active school.
     */
    public function transfer(Request $request, HgeUpload $upload, UploadMover $mover): RedirectResponse
    {
        $result = $mover->transfer($upload->load('school'), $request->validate(['school_id' => ['required', 'integer']])['school_id']);

        return $this->moved($upload, $result, 'hge.upload.transferred');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function moved(HgeUpload $upload, array $result, string $action): RedirectResponse
    {
        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        AuditLog::record($action, $upload, before: ['school' => $result['from']], after: ['school' => $result['to'], 'records' => $result['records'], 'file' => $result['file']]);

        return back()->with('status', "Moved from {$result['from']} to {$result['to']}. {$result['records']} saved record(s) moved with it.");
    }

    /**
     * Reads an uploaded Excel template again, for an upload whose template was
     * corrected or whose records need redoing. Done at once (a template needs
     * no AI): its rows are merged with the saved records (a record with a filed
     * application is kept as it is) and staged for review.
     */
    public function reread(Request $request, HgeUpload $upload): JsonResponse
    {
        if (! str_ends_with($upload->stored_filename, '.xlsx')) {
            return $this->refuse('Only an Excel template upload can be read again this way.');
        }

        $parsed = TemplateSheet::parse(TemplateSheet::read(Storage::disk('hge')->path($upload->path)) ?? []);

        if ($parsed['status'] !== 'success') {
            return $this->refuse('The template could not be read again. It may have been edited into an invalid format.');
        }

        $merged = Reextraction::merge($upload, $parsed['rows']);

        HgeDraft::updateOrCreate(['upload_id' => $upload->id], ['rows' => $merged['rows'], 'removals' => null, 'saved_by' => $request->user()->id]);
        $upload->update(['extraction_status' => UploadStatus::Extracted]);
        AuditLog::record('hge.extraction.started', $upload, after: ['mode' => 'template']);

        return response()->json(['status' => 'success', 'message' => count($merged['rows']).' record(s) staged for review.', 'rows' => count($merged['rows'])]);
    }

    /**
     * The live state of an upload's extraction, polled by the page.
     */
    public function progress(HgeUpload $upload): JsonResponse
    {
        $progress = ExtractionProgress::read($upload->id) ?? ['state' => 'idle', 'percent' => 0, 'label' => '', 'message' => null, 'has_more' => false];

        return response()->json([...$progress, ...$this->summary($upload->refresh())]);
    }

    public function downloadTemplate(Request $request): BinaryFileResponse
    {
        $school = HgeSchool::findOrFail($request->integer('school_id'));
        $path = TemplateSheet::build($school->school_name, $school->campus);
        $name = trim(preg_replace('/[^A-Za-z0-9]+/', '_', trim($school->school_name.' '.$school->campus)) ?? '', '_');

        return response()->download($path, "Latin_Honor_Template_{$name}.xlsx")->deleteFileAfterSend();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(array $result): JsonResponse
    {
        $status = match ($result['status']) {
            'success' => 200,
            'duplicate' => 409,
            default => 422,
        };

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
            'upload' => isset($result['upload']) ? $this->summary($result['upload']->load('school')) : null,
            'existing' => $result['existing'] ?? null,
        ], $status);
    }

    private function refuse(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], $status);
    }

    private function canContinue(HgeUpload $upload): bool
    {
        return $upload->total_pages !== null && $upload->extracted_through_page > 0 && $upload->extracted_through_page < $upload->total_pages;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(HgeUpload $upload): array
    {
        return UploadSummary::of($upload);
    }
}
