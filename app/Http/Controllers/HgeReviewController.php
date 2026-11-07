<?php

namespace App\Http\Controllers;

use App\Enums\LatinHonor;
use App\Models\AuditLog;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use App\Support\Hge\DuplicateFinder;
use App\Support\Hge\DuplicateNames;
use App\Support\Hge\Extraction\HonorRows;
use App\Support\Hge\RecycleBin;
use App\Support\Hge\ReviewImport;
use App\Support\Hge\ReviewSaver;
use App\Support\Hge\SpreadsheetReader;
use App\Support\Hge\StagedRows;
use App\Support\Hge\UploadSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Review of an upload's extracted rows (HGE, admin only): the rows are looked
 * over and corrected in the browser, kept as a draft if the work is not done,
 * and saved as the official records when it is. See ReviewSaver.
 */
class HgeReviewController extends Controller
{
    public function show(HgeUpload $upload, ReviewSaver $saver, DuplicateFinder $duplicates): Response|RedirectResponse
    {
        $upload->load('school');

        if (UploadSummary::needsMoreReading($upload)) {
            return redirect()->route('hge.uploads.show', $upload)->with('error', 'Finish reading all the pages before reviewing this upload.');
        }

        $review = $saver->load($upload);
        $badges = $duplicates->badges($review['rows'], $duplicates->savedByName($upload->id));

        return Inertia::render('Hge/Review/Index', [
            'upload' => [
                ...UploadSummary::of($upload),
                'uploaded_at' => $upload->created_at?->toDateString(),
                'file_url' => route('hge.uploads.file', $upload),
            ],
            'rows' => collect($review['rows'])->values()->map(fn (array $row, int $index) => [...$row, 'duplicate' => $badges[$index] ?? null])->all(),
            'removals' => $review['removals'],
            'source' => $review['source'],
            'resumedAt' => $review['source'] === 'draft' ? $review['resumed_at'] : null,
            'honors' => collect(LatinHonor::cases())->map(fn (LatinHonor $honor) => $honor->value),
        ]);
    }

    public function saveDraft(Request $request, HgeUpload $upload, ReviewSaver $saver): JsonResponse
    {
        [$rows, $removals] = $this->payload($request);

        $saver->saveDraft($upload, $rows, $removals, $request->user());
        AuditLog::record('hge.draft.saved', $upload, after: ['rows' => count($rows)]);

        return response()->json(['status' => 'success', 'message' => count($rows).' record(s) saved as a draft. You can resume this review later.']);
    }

    /**
     * The names in the review that appear twice or are already saved elsewhere,
     * asked before saving. A prompt, not a gate: saving does not enforce it.
     */
    public function duplicates(Request $request, HgeUpload $upload, DuplicateFinder $duplicates): JsonResponse
    {
        [$rows] = $this->payload($request);

        return response()->json(['status' => 'success', 'groups' => $duplicates->groups($rows, $duplicates->savedByName($upload->id))]);
    }

    /**
     * A person has looked at the chosen rows and confirms they are duplicates of
     * records already saved. What was found about each is kept against the saved
     * original (Look-Up then shows "Duplicate found"); the caller removes the rows.
     */
    public function confirmDuplicates(Request $request, HgeUpload $upload, DuplicateFinder $duplicates): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        [$rows] = $this->payload($request);

        if (! RecycleBin::isValidReason($request->string('reason')->toString())) {
            return response()->json(['status' => 'error', 'message' => 'The reason must be plain text (letters and numbers only), not "N/A", "-" or other special characters.'], 422);
        }

        if ($rows === [] || collect($rows)->contains(fn (array $row) => ! empty($row['locked']))) {
            return response()->json(['status' => 'error', 'message' => $rows === [] ? 'No records were chosen.' : StagedRows::LOCKED_MESSAGE], 422);
        }

        $upload->load('school');
        $found = $duplicates->recordFindings($upload, $rows, $request->user());
        AuditLog::record('hge.duplicates.confirmed', $upload, after: [...$found, 'reason' => $request->string('reason')->toString()]);

        return response()->json(['status' => 'success', ...$found]);
    }

    public function save(Request $request, HgeUpload $upload, ReviewSaver $saver, DuplicateFinder $duplicates): JsonResponse
    {
        [$rows, $removals] = $this->payload($request);

        $result = $saver->save($upload, $rows, $removals, $request->user());

        if (! $result['ok']) {
            return response()->json(['status' => 'error', 'message' => $result['message']], 422);
        }

        AuditLog::record('hge.records.saved', $upload, after: ['saved' => $result['saved'], 'added' => $result['added'], 'updated' => $result['updated'], 'removed' => $result['removed']]);

        // The reasons given for taking rows out of the review, kept in the audit trail.
        if ($removals !== []) {
            AuditLog::record('hge.records.removed', $upload, after: ['removals' => array_map(fn (array $removal) => ['name' => $removal['name'] ?? null, 'reason' => $removal['reason'] ?? null], $removals)]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['saved'].' record(s) saved.',
            'removed_count' => $result['removed'],
            'duplicate_count' => $this->duplicateCount($upload, $duplicates),
            'redirect' => route('hge.uploads.show', $upload),
        ]);
    }

    /**
     * Rows from a spreadsheet, for the review to add. Nothing is saved here.
     */
    public function import(Request $request, HgeUpload $upload): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'extensions:'.implode(',', SpreadsheetReader::EXTENSIONS), 'max:10240']], [
            'file.extensions' => 'Only Excel (.xlsx or .xls) or CSV files are accepted.',
            'file.max' => 'The file exceeds the maximum allowed size of 10 MB.',
        ]);

        $file = $request->file('file');
        $read = SpreadsheetReader::readFile($file->getRealPath(), $file->getClientOriginalName());

        if (! $read['ok']) {
            return response()->json(['status' => 'error', 'message' => $read['error']], 422);
        }

        $parsed = ReviewImport::parse($read['rows'], HonorRows::fallbackYear($upload->school_year));

        if (! $parsed['ok']) {
            return response()->json(['status' => 'error', 'message' => $parsed['error']], 422);
        }

        return response()->json(['status' => 'success', 'rows' => $parsed['rows'], 'skipped' => $parsed['skipped'], 'undated' => $parsed['undated']]);
    }

    public function importTemplate(): BinaryFileResponse
    {
        return response()->download(ReviewImport::buildTemplate(), 'Latin_Honor_Review_Import_Template.xlsx')->deleteFileAfterSend();
    }

    /**
     * The cleaned rows and removal reasons of a request.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function payload(Request $request): array
    {
        $request->validate([
            'rows' => ['present', 'array', 'max:'.StagedRows::MAX_ROWS],
            'removals' => ['nullable', 'array', 'max:'.StagedRows::MAX_ROWS],
        ]);

        $removals = collect($request->input('removals', []))->filter(fn ($removal) => is_array($removal))->map(fn (array $removal) => [
            'id' => isset($removal['id']) ? (int) $removal['id'] : null,
            'name' => mb_substr(trim((string) ($removal['name'] ?? '')), 0, 255),
            'reason' => mb_substr(trim((string) ($removal['reason'] ?? '')), 0, 500),
        ])->values()->all();

        return [StagedRows::clean($request->input('rows', [])), $removals];
    }

    /**
     * How many of this upload's saved records share their name with a record saved elsewhere.
     */
    private function duplicateCount(HgeUpload $upload, DuplicateFinder $duplicates): int
    {
        $elsewhere = $duplicates->savedByName($upload->id, 1);

        return HgeGraduate::query()->where('upload_id', $upload->id)->pluck('graduate_name')
            ->filter(fn (string $name) => ! DuplicateNames::isBlank($name) && isset($elsewhere[DuplicateNames::key($name)]))
            ->count();
    }
}
