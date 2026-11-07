<?php

namespace App\Support\Hge\Extraction;

use App\Enums\UploadStatus;
use App\Models\HgeDraft;
use App\Models\HgeOcrKeyword;
use App\Models\HgeUpload;
use App\Support\Hge\Reextraction;
use Illuminate\Support\Facades\Storage;

/**
 * Reads a whole upload without AI, when AI could not (no key, quota, a scan it
 * could not follow) or the person prefers it.
 *
 * - `text`: the PDF's own text layer. Fast and free; fails on a scan.
 * - `ocr`: the text layer first, and only if that finds nothing, OCR (pages
 *   to images, then Tesseract). OCR is slow and the least accurate, so it is
 *   only ever run when the person asks for it.
 *
 * Unlike the AI path this reads the whole document in one go. Whatever was
 * staged before is replaced only once the new read has produced rows, so a
 * failed attempt never destroys a still-valid draft.
 */
class FallbackRunner
{
    public const MODES = ['text', 'ocr'];

    public function __construct(private readonly PdfTools $pdf, private readonly OcrTools $tools) {}

    /**
     * @param  callable(int, string): void  $progress  percent and label
     */
    public function run(HgeUpload $upload, string $mode, ?int $userId, callable $progress): ChunkOutcome
    {
        $absolute = Storage::disk('hge')->path($upload->path);
        $isImage = in_array(strtolower(pathinfo($upload->stored_filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true);
        $keywords = HgeOcrKeyword::query()->pluck('keyword')->all();

        if ($mode === 'text' && $isImage) {
            return ChunkOutcome::failed('A photo has no text layer to read. Use OCR instead.');
        }

        $result = ExtractionResult::failed();

        if (! $isImage) {
            $progress(20, 'Reading the document text…');
            $result = (new TextExtractor($keywords))->extract($absolute);
        }

        if (! $result->ok && $mode === 'text') {
            return ChunkOutcome::failed('No readable text was found in this PDF; it may be a scan. Try OCR.');
        }

        if (! $result->ok) {
            $missing = $this->tools->missingFor($isImage);

            if ($missing !== []) {
                return ChunkOutcome::failed('OCR needs '.implode(' and ', array_map('ucfirst', $missing)).', which '.(count($missing) > 1 ? 'are' : 'is').' not installed on the server.');
            }

            $progress(50, $isImage ? 'Preparing the image for OCR…' : 'Turning the pages into images…');
            $result = (new OcrExtractor($this->pdf, $this->tools, $keywords, function (int $page, int $total) use ($progress): void {
                // Reading pages is the one stage with a real percentage: spread it over 55–95%.
                $progress(55 + (int) floor($page / max(1, $total) * 40), "Reading page {$page} of {$total} (OCR)…");
            }))->extract($absolute);
        }

        if (! $result->ok) {
            return ChunkOutcome::failed('No graduate rows could be read from this file. Add the records with an Excel template instead.');
        }

        $progress(98, 'Saving the rows…');
        $rows = HonorRows::withYears($result->rows, HonorRows::fallbackYear($upload->school_year));

        // Records already saved for this upload keep their filed applications (see Reextraction).
        $rows = Reextraction::merge($upload, $rows)['rows'];

        // Replaces any AI draft, its removal reasons and its page cursor, now that this read has rows.
        HgeDraft::updateOrCreate(['upload_id' => $upload->id], ['rows' => $rows, 'removals' => null, 'saved_by' => $userId]);
        $upload->update(['total_pages' => null, 'extracted_through_page' => 0, 'extraction_status' => UploadStatus::Extracted]);

        return ChunkOutcome::ok(count($rows), false, 0, 0);
    }
}
