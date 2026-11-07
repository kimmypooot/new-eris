<?php

namespace App\Support\Hge\Extraction;

use Symfony\Component\Process\Process;

/**
 * Tesseract, the OCR program, and the check that both OCR programs (it and
 * Ghostscript, which turns PDF pages into images) are installed. These are
 * installed on the server, not PHP packages; nothing here installs them.
 */
class OcrTools
{
    private const PAGE_TIMEOUT_SECONDS = 120;

    public function __construct(private readonly PdfTools $pdf) {}

    /**
     * The Tesseract executable: the configured path, the usual Windows
     * install folder, or `tesseract` on the PATH.
     */
    public function tesseract(): string
    {
        if ($configured = config('hge.tools.tesseract')) {
            return $configured;
        }

        $windows = 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe';

        return PHP_OS_FAMILY === 'Windows' && is_file($windows) ? $windows : 'tesseract';
    }

    public function tesseractAvailable(): bool
    {
        $process = new Process([$this->tesseract(), '--version']);

        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return $process->isSuccessful();
    }

    /**
     * Which programs are installed.
     *
     * @return array{ghostscript: bool, tesseract: bool}
     */
    public function status(): array
    {
        return ['ghostscript' => $this->pdf->isAvailable(), 'tesseract' => $this->tesseractAvailable()];
    }

    /**
     * The names of the programs OCR needs that are missing: Tesseract always,
     * Ghostscript too unless the file is already an image.
     *
     * @return list<string>
     */
    public function missingFor(bool $isImage): array
    {
        $status = $this->status();

        return array_keys(array_filter(
            $isImage ? ['tesseract' => $status['tesseract']] : $status,
            fn (bool $installed) => ! $installed,
        ));
    }

    /**
     * The text Tesseract reads from one image, or null if it fails on it.
     */
    public function recognize(string $imagePath): ?string
    {
        $process = new Process([$this->tesseract(), $imagePath, 'stdout']);
        $process->setTimeout(self::PAGE_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $e) {
            logger()->warning("Tesseract failed on {$imagePath}: ".$e->getMessage());

            return null;
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}
