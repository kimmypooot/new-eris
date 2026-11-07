<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Hge\Backups;
use App\Support\Hge\Bulk\BulkApplier;
use App\Support\Hge\Bulk\BulkMatcher;
use App\Support\Hge\Bulk\BulkParser;
use App\Support\Hge\Bulk\BulkReview;
use App\Support\Hge\Bulk\BulkWorkbooks;
use App\Support\Hge\SpreadsheetReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin Tools (HGE, admin only): the bulk filing of applications from a sheet of
 * applicants, and backups of the HGE data.
 *
 * Bulk filing is always upload, then preview (a dry run: nothing is written),
 * then confirm. The preview is held for 30 minutes under a one-time token tied to
 * the person who made it; confirming files the matches and saves the uncertain
 * applicants for review in one transaction.
 */
class HgeToolsController extends Controller
{
    private const PREVIEW_MINUTES = 30;

    private const LISTED_ERRORS = 300;

    public function index(Backups $backups, BulkReview $review): Response
    {
        return Inertia::render('Hge/Tools/Index', [
            'pending' => $review->pendingCount(),
            'backups' => $backups->all(),
            'limits' => ['megabytes' => BulkParser::MAX_BYTES / 1048576, 'rows' => BulkParser::MAX_ROWS],
        ]);
    }

    public function bulkPreview(Request $request, BulkMatcher $matcher, BulkReview $review): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'extensions:'.implode(',', SpreadsheetReader::EXTENSIONS), 'max:'.(BulkParser::MAX_BYTES / 1024)]], [
            'file.required' => 'Choose an .xls, .xlsx or .csv file to upload.',
            'file.extensions' => 'Only .xls, .xlsx or .csv files are accepted.',
            'file.max' => 'The file is too large (limit '.(BulkParser::MAX_BYTES / 1048576).' MB).',
        ]);

        // Parsing up to 50,000 rows and matching each against every saved name can take a few seconds.
        @set_time_limit(180);

        $file = $request->file('file');
        $read = SpreadsheetReader::readFile($file->getRealPath(), $file->getClientOriginalName());

        if (! $read['ok']) {
            return $this->fail($read['error']);
        }

        $parsed = BulkParser::parse($read['rows'], $read['date1904']);

        if (! $parsed['ok']) {
            return $this->fail($parsed['error']);
        }

        if ($parsed['people'] === [] && $parsed['errors'] === []) {
            return $this->fail('The file has no data rows below the header.');
        }

        $preview = $matcher->preview($parsed['people'], $parsed['errors']);
        // A matched row whose date breaks the year rule is reported with the unreadable ones, never filed.
        $errors = [...$parsed['errors'], ...$preview['date_errors']];

        // Applicants an administrator already filed or dismissed (or whose records are all filed for that
        // date) are never raised again, so they are not "needs review": counting them would promise a review that is not there.
        $verdicts = $review->classify($preview['review']);
        $open = array_values(array_filter($preview['review'], fn ($item, $i) => $verdicts[$i] === 'open', ARRAY_FILTER_USE_BOTH));
        $counts = [...$preview['counts'], 'review' => count($open), 'handled' => count($preview['review']) - count($open)];

        $token = bin2hex(random_bytes(16));
        $label = mb_substr(preg_replace('/[^A-Za-z0-9 ._()\-]/', '', basename($file->getClientOriginalName())) ?? '', 0, 80);

        Cache::put("hge:bulk:{$token}", [
            'user_id' => $request->user()->id,
            'filename' => $label,
            'pairs' => $preview['to_file'],
            'review' => $open,
            'invalid' => $errors,
        ], now()->addMinutes(self::PREVIEW_MINUTES));

        return response()->json([
            'status' => 'success',
            'token' => $token,
            'filename' => $label,
            'rows_read' => $parsed['rows_read'],
            'duplicate_rows' => $parsed['duplicate_rows'],
            'counts' => $counts,
            'invalid' => array_slice($errors, 0, self::LISTED_ERRORS),
        ]);
    }

    public function bulkApply(Request $request, BulkApplier $applier): JsonResponse
    {
        // One-time: whatever happens next, this preview cannot be confirmed twice.
        $staged = $this->takePreview($request, forget: true);

        if ($staged === null) {
            return $this->fail('There is no preview to confirm, or it expired. Please upload the file again.');
        }

        $result = $applier->apply($staged['pairs'], $staged['review'], $request->user(), $staged['filename']);
        $saved = $result['review']['added'] + $result['review']['updated'];

        AuditLog::record('hge.application.bulk_filed', after: [
            'file' => $staged['filename'], 'filed' => $result['filed'], 'approved' => $result['approved'], 'skipped' => $result['skipped'],
            'left_out_date' => $result['invalid_date'], 'saved_for_review' => $saved,
        ]);

        return response()->json([
            'status' => 'success',
            'filed' => $result['filed'],
            'approved' => $result['approved'],
            'skipped' => $result['skipped'],
            'invalid_date' => $result['invalid_date'],
            'review_added' => $result['review']['added'],
            'review_updated' => $result['review']['updated'],
            'review_skipped' => $result['review']['skipped'],
            'message' => number_format($result['filed']).' application(s) filed, '.number_format($result['approved']).' approved.',
        ]);
    }

    public function bulkReport(Request $request): BinaryFileResponse
    {
        $staged = $this->takePreview($request, forget: false) ?? abort(404, 'There is no preview to report on. Please upload the file again.');

        return response()->download(BulkWorkbooks::reviewReport($staged['review'], $staged['invalid']), 'HGE_BULK_UPDATE_REVIEW.xlsx')->deleteFileAfterSend();
    }

    public function bulkTemplate(): BinaryFileResponse
    {
        return response()->download(BulkWorkbooks::template(), 'HGE_Bulk_Update_Template.xlsx')->deleteFileAfterSend();
    }

    /**
     * The NEEDS REVIEW list: applicants the preview could not place with confidence.
     */
    public function reviewItems(Request $request, BulkReview $review): JsonResponse
    {
        return response()->json($review->pending($request->integer('limit', 100), $request->integer('offset', 0)));
    }

    public function resolveItem(Request $request, int $item, BulkReview $review): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:file,approve,dismiss'], 'graduate_id' => ['required_unless:action,dismiss', 'nullable', 'integer']]);

        $result = match ($data['action']) {
            'dismiss' => $review->dismiss($item, $request->user()),
            'approve' => $review->approve($item, (int) $data['graduate_id'], $request->user()),
            default => $review->file($item, (int) $data['graduate_id'], $request->user()),
        };

        if (! $result['ok']) {
            return $this->fail($result['error']);
        }

        if ($data['action'] === 'dismiss') {
            AuditLog::record('hge.application.bulk_dismissed', after: ['item' => $item]);
        } else {
            AuditLog::record('hge.application.bulk_resolved', after: ['person' => $result['person'], 'graduate' => $result['graduate_name'], 'date' => $result['date'], 'action' => $data['action']]);
        }

        return response()->json([
            'status' => 'success',
            'message' => ['file' => 'Application filed.', 'approve' => 'Application approved.', 'dismiss' => 'Item dismissed. Nothing was filed.'][$data['action']],
            'pending' => $review->pendingCount(),
        ]);
    }

    public function backupStore(Backups $backups): RedirectResponse
    {
        $name = $backups->create();
        AuditLog::record('hge.backup.created', after: ['file' => $name]);

        return back()->with('status', "Backup {$name} created.");
    }

    public function backupDownload(Backups $backups, string $name): StreamedResponse
    {
        $path = $backups->path($name) ?? abort(404);
        AuditLog::record('hge.backup.downloaded', after: ['file' => $name]);

        return Storage::disk('hge')->download($path);
    }

    public function backupDestroy(Backups $backups, string $name): RedirectResponse
    {
        Storage::disk('hge')->delete($backups->path($name) ?? abort(404));
        AuditLog::record('hge.backup.deleted', after: ['file' => $name]);

        return back()->with('status', 'Backup deleted.');
    }

    /**
     * The preview behind a token, if it is the asker's own and has not expired.
     *
     * @return array<string, mixed>|null
     */
    private function takePreview(Request $request, bool $forget): ?array
    {
        $token = (string) ($request->input('token') ?? $request->query('token'));

        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $staged = Cache::get("hge:bulk:{$token}");

        // Someone else's preview is left alone: it is neither shown nor used up.
        if (! is_array($staged) || $staged['user_id'] !== $request->user()->id) {
            return null;
        }

        $forget && Cache::forget("hge:bulk:{$token}");

        return $staged;
    }

    private function fail(string $message): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], 422);
    }
}
