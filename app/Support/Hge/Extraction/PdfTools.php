<?php

namespace App\Support\Hge\Extraction;

use Symfony\Component\Process\Process;

/**
 * Ghostscript, for the two jobs the AI chunking needs: how many pages a PDF
 * has, and a standalone copy of a page range. Ghostscript is an installed
 * program (HGE_GHOSTSCRIPT_PATH, or found on the usual paths), not a PHP package.
 */
class PdfTools
{
    private const TIMEOUT_SECONDS = 120;

    /** Rasterising a whole list at 300 dpi is the slow part of OCR. */
    private const RASTERIZE_TIMEOUT_SECONDS = 600;

    /**
     * The Ghostscript executable: the configured path, a version-folder match on
     * Windows, or `gs` on the PATH.
     */
    public function executable(): string
    {
        if ($configured = config('hge.tools.ghostscript')) {
            return $configured;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $found = glob('C:\\Program Files\\gs\\gs*\\bin\\gswin64c.exe') ?: [];
            natsort($found);

            if ($found !== []) {
                return (string) end($found);
            }
        }

        return 'gs';
    }

    public function isAvailable(): bool
    {
        $process = new Process([$this->executable(), '--version']);

        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return $process->isSuccessful();
    }

    /**
     * Page count via Ghostscript's own `pdfpagecount` operator. The sandbox
     * blocks the raw PostScript `file` operator, so the exact path is permitted.
     */
    public function countPages(string $path): ?int
    {
        if (! is_file($path)) {
            return null;
        }

        $normalized = str_replace('\\', '/', $path);
        $literal = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $normalized);
        $process = new Process([$this->executable(), '-q', '-dNODISPLAY', "--permit-file-read={$normalized}", '-c', "({$literal}) (r) file runpdfbegin pdfpagecount = quit"]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $e) {
            logger()->warning('Ghostscript page count failed: '.$e->getMessage());

            return null;
        }

        $count = (int) trim(strrchr("\n".trim($process->getOutput()), "\n") ?: '');

        return $process->isSuccessful() && $count > 0 ? $count : null;
    }

    /**
     * Pages `$first` to `$last` (1-based, inclusive) as a new standalone PDF in
     * the temp folder; the caller deletes it. Null if Ghostscript fails.
     */
    public function slice(string $path, int $first, int $last): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $output = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_chunk_'.bin2hex(random_bytes(6)).'.pdf';
        $process = new Process([$this->executable(), '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite', "-dFirstPage={$first}", "-dLastPage={$last}", "-sOutputFile={$output}", $path]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $e) {
            logger()->warning('Ghostscript page slice failed: '.$e->getMessage());

            return null;
        }

        return $process->isSuccessful() && is_file($output) ? $output : null;
    }

    /**
     * Every page as a 300 dpi PNG (page_001.png, ...) in `$folder`, for OCR.
     * Empty if Ghostscript fails.
     *
     * @return list<string>
     */
    public function rasterize(string $path, string $folder): array
    {
        if (! is_file($path)) {
            return [];
        }

        $process = new Process([$this->executable(), '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=png16m', '-r300', '-sOutputFile='.$folder.DIRECTORY_SEPARATOR.'page_%03d.png', $path]);
        $process->setTimeout(self::RASTERIZE_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $e) {
            logger()->warning('Ghostscript rasterising failed: '.$e->getMessage());

            return [];
        }

        $images = glob($folder.DIRECTORY_SEPARATOR.'page_*.png') ?: [];
        sort($images);

        return $process->isSuccessful() ? $images : [];
    }

    /**
     * The next page range to extract, or null once every page is covered.
     *
     * @return array{first: int, last: int}|null
     */
    public static function nextRange(int $extractedThrough, int $totalPages, int $chunkSize): ?array
    {
        if ($extractedThrough >= $totalPages) {
            return null;
        }

        return ['first' => $extractedThrough + 1, 'last' => min($extractedThrough + $chunkSize, $totalPages)];
    }
}
