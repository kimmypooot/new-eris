<?php

namespace App\Support\Hge\Extraction;

use App\Enums\UploadStatus;
use App\Models\HgeDraft;
use App\Models\HgeUpload;
use App\Support\Hge\Reextraction;
use Illuminate\Support\Facades\Storage;

/**
 * Extracts one chunk (a few pages) of an upload with AI and stages its rows.
 *
 * A list is read in chunks of `hge.ai.chunk_page_size` pages, with no
 * exemption for a short document: a dense page is slow, so small requests keep
 * each under the time limit and a failed chunk costs only itself. The first
 * chunk of a fresh attempt replaces any earlier staged rows (only once it has
 * succeeded, so a failed retry never destroys a still-valid draft); later
 * chunks append. An image is a single page, sent as stored.
 *
 * Each provider segment (Claude keys first, then Gemini) is tried until one
 * returns rows, within one shared time budget.
 */
class ChunkRunner
{
    /** The job's time limit is 300s; the AI part stays inside this, the rest saves the rows. */
    public const BUDGET_SECONDS = 255;

    public function __construct(private readonly PdfTools $pdf) {}

    /**
     * @param  callable(int, string): void  $progress  percent and label
     */
    public function run(HgeUpload $upload, bool $continuing, float $startedAt, ?int $userId, callable $progress): ChunkOutcome
    {
        $isImage = in_array(strtolower(pathinfo($upload->stored_filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true);
        $absolute = Storage::disk('hge')->path($upload->path);

        if (! $continuing) {
            // Progress bookkeeping carries no user data, so it resets at once.
            $upload->update(['total_pages' => null, 'extracted_through_page' => 0]);
        }

        $total = $isImage ? 1 : ($upload->total_pages ?? $this->pdf->countPages($absolute));

        if ($total === null) {
            return ChunkOutcome::failed('The file could not be processed. Is Ghostscript installed?');
        }

        $range = PdfTools::nextRange((int) $upload->extracted_through_page, $total, max(1, (int) config('hge.ai.chunk_page_size')));

        if ($range === null) {
            return ChunkOutcome::failed('All pages have already been extracted for this upload.');
        }

        $chunkPath = $isImage ? $absolute : $this->pdf->slice($absolute, $range['first'], $range['last']);

        if ($chunkPath === null) {
            return ChunkOutcome::failed('The file could not be processed.');
        }

        try {
            $result = $this->askAi($chunkPath, $startedAt, $isImage ? 'Sending the image to the AI…' : "Sending pages {$range['first']}–{$range['last']} to the AI…", $progress);
        } finally {
            if (! $isImage) {
                @unlink($chunkPath);
            }
        }

        // A page with nothing on it (the signature page at the end) is fine after earlier
        // chunks; an upload that has produced no rows at all still counts as failed.
        if ($result['result']->ok && $result['result']->rows === [] && ! $continuing) {
            $result['result'] = ExtractionResult::failed();
        }

        if (! $result['result']->ok) {
            return ChunkOutcome::failed(self::failureMessage($result['result'], $result['provider']).' Pages '.($isImage ? '' : "{$range['first']}–{$range['last']} ").'were not extracted. Please try again.');
        }

        $rows = HonorRows::withYears($result['result']->rows, HonorRows::fallbackYear($upload->school_year));
        $existing = $continuing ? HgeDraft::where('upload_id', $upload->id)->first() : null;

        // An upload whose records are already saved is being read again: records with a filed
        // application are carried along untouched (first chunk only), and a new row matching a
        // saved one takes over its id. A first-time read has nothing saved, so rows pass as they are.
        $rows = Reextraction::merge($upload, $rows, $existing?->rows ?? [], ! $continuing)['rows'];

        // A fresh attempt also forgets the removal reasons of the review it replaces.
        HgeDraft::updateOrCreate(
            ['upload_id' => $upload->id],
            ['rows' => [...($existing?->rows ?? []), ...$rows], 'saved_by' => $userId, ...($continuing ? [] : ['removals' => null])],
        );

        // Only now move the cursor: had the rows not been saved, "continue" would skip these pages for good.
        $upload->update(['total_pages' => $total, 'extracted_through_page' => $range['last'], 'extraction_status' => UploadStatus::Draft]);

        return ChunkOutcome::ok(count($rows), $range['last'] < $total, $range['last'], $total);
    }

    /**
     * @param  callable(int, string): void  $progress
     * @return array{result: ExtractionResult, provider: string}
     */
    private function askAi(string $path, float $startedAt, string $label, callable $progress): array
    {
        $segments = AiKeySlots::segments() ?: [['provider' => 'gemini', 'keys' => []]];
        $overall = $startedAt + self::BUDGET_SECONDS;
        $result = ExtractionResult::failed();
        $provider = 'gemini';

        $progress(15, $label);

        foreach ($segments as $index => $segment) {
            $provider = $segment['provider'];
            $extractor = $provider === 'claude' ? new ClaudeExtractor($segment['keys']) : new GeminiExtractor($segment['keys']);
            $extractor->setDeadline(AiKeySlots::segmentDeadline(microtime(true), $overall, $index < count($segments) - 1));

            $result = $extractor->extract($path);

            // Usage has room and the service answered, so this was likely a transient overload
            // or a one-off unparseable answer: one extra try (bounded, not a loop).
            if (! $result->ok && ! $this->quotaUsedUp($provider, $result) && ! $result->unreachable && ! $result->timedOut) {
                $progress(25, 'Retrying the AI extraction…');
                $result = $extractor->extract($path);
            }

            if ($result->ok) {
                break;
            }
        }

        return ['result' => $result, 'provider' => $provider];
    }

    private function quotaUsedUp(string $provider, ExtractionResult $result): bool
    {
        return $provider === 'claude' ? $result->quota : AiUsage::isQuotaExhausted();
    }

    private static function failureMessage(ExtractionResult $result, string $provider): string
    {
        return match (true) {
            $result->quota || ($provider === 'gemini' && AiUsage::isQuotaExhausted()) => $provider === 'claude' ? 'The Claude API quota or credit has been used up.' : "Today's free AI extraction quota has been used up.",
            $result->unreachable => 'The AI extraction service could not be reached.',
            $result->timedOut => 'The AI took too long to answer for these pages.',
            default => 'AI extraction was unable to process these pages.',
        };
    }
}
