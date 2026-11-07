<?php

namespace App\Support\Aton;

use App\Models\AtonSplit;
use App\Models\AtonUpload;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Splits an uploaded certificate PDF into one PDF per page, naming each from
 * the text on its page. Every page is handled on its own: one that cannot be
 * read or written is counted as failed and skipped, never ending the batch. A
 * page whose text gave no usable name, or whose name is already taken, is
 * kept but flagged for review instead of being dropped.
 */
class PdfSplitter
{
    private const MAX_SUFFIX = 100;

    /**
     * Splits the upload from the page after the last one done, so a run that
     * was cut short carries on instead of starting over.
     */
    public function run(AtonUpload $upload): void
    {
        $upload->update(['status' => AtonUpload::PROCESSING, 'started_at' => $upload->started_at ?? now(), 'error_message' => null]);

        try {
            $source = Storage::path($upload->path);
            $pages = (new Parser)->parseFile($source)->getPages();
            $upload->update(['total_pages' => count($pages)]);

            for ($index = $upload->pages_done; $index < count($pages); $index++) {
                $this->splitPage($upload, $source, $index, $pages[$index]->getText());

                if (($index + 1) % 5 === 0) {
                    $upload->update(['pages_done' => $index + 1]);
                }
            }

            $upload->update(['pages_done' => count($pages), 'status' => AtonUpload::DONE, 'finished_at' => now(), 'carry_over' => null]);
        } catch (Throwable $e) {
            $upload->update(['status' => AtonUpload::FAILED, 'error_message' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
            report($e);
        }
    }

    /**
     * Sets an upload up to be split again: its splits and their files go, the
     * signatory and print state of each certificate is kept to put back on the
     * certificate that comes out with the same CSEPPT and examinee number.
     */
    public function reset(AtonUpload $upload): void
    {
        $carry = [];

        foreach ($upload->splits()->get() as $split) {
            if ($split->isSigned() || $split->printed_at !== null) {
                $carry[$split->cseppt.'|'.$split->exam_no] = [
                    'signatory_name' => $split->signatory_name,
                    'signatory_title' => $split->signatory_title,
                    'printed_at' => $split->printed_at?->toDateTimeString(),
                ];
            }

            Storage::delete($split->path);
        }

        $upload->splits()->delete();
        $upload->update([
            'status' => AtonUpload::QUEUED,
            'total_pages' => 0,
            'pages_done' => 0,
            'written' => 0,
            'flagged' => 0,
            'failed' => 0,
            'error_message' => null,
            'carry_over' => $carry === [] ? null : $carry,
            'started_at' => null,
            'finished_at' => null,
        ]);
    }

    private function splitPage(AtonUpload $upload, string $source, int $index, string $text): void
    {
        try {
            $info = PageInfo::parse($text);
            $flagged = PageInfo::incomplete($info);
            $reason = $flagged ? AtonSplit::EXTRACTION_FAILED : null;
            $base = $info['cseppt'].'_'.$info['name'].'_'.$info['exam_no'];

            $resolved = self::uniqueFilename($base);

            if ($resolved === null) {
                $upload->increment('failed');

                return;
            }

            if ($resolved['deduped']) {
                $flagged = true;
                $reason = AtonSplit::DUPLICATE_KEY;
            }

            $path = 'aton/splits/'.$resolved['filename'];
            Storage::put($path, $this->pageAsPdf($source, $index + 1));

            AtonSplit::create([
                'aton_upload_id' => $upload->id,
                'page' => $index + 1,
                ...$info,
                'filename' => $resolved['filename'],
                'path' => $path,
                'needs_review' => $flagged,
                'review_reason' => $reason,
                ...($upload->carry_over[$info['cseppt'].'|'.$info['exam_no']] ?? []),
            ]);

            $upload->increment('written');

            if ($flagged) {
                $upload->increment('flagged');
            }
        } catch (Throwable $e) {
            $upload->increment('failed');
            report($e);
        }
    }

    /**
     * A filename not yet used by any split: the base name, else with _2, _3 ...
     * Null if a hundred are taken.
     *
     * @return array{filename: string, deduped: bool}|null
     */
    public static function uniqueFilename(string $base, ?int $ignoreId = null): ?array
    {
        $filename = $base.'.pdf';
        $suffix = 1;

        while (AtonSplit::where('filename', $filename)->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists()) {
            if (++$suffix > self::MAX_SUFFIX) {
                return null;
            }

            $filename = $base.'_'.$suffix.'.pdf';
        }

        return ['filename' => $filename, 'deduped' => $suffix > 1];
    }

    private function pageAsPdf(string $source, int $page): string
    {
        $pdf = new Fpdi;
        $pdf->setSourceFile($source);
        $template = $pdf->importPage($page);
        $size = $pdf->getTemplateSize($template);
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($template);

        return $pdf->Output('S');
    }
}
