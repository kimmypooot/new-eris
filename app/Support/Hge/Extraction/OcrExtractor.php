<?php

namespace App\Support\Hge\Extraction;

/**
 * The slowest, least accurate reader, used only when the person chooses it: a
 * PDF's pages are turned into images (Ghostscript), each is read by Tesseract,
 * and the combined text is parsed like a text layer. A JPG/PNG photo is OCRed
 * as it is. A page Tesseract fails on is skipped, not fatal.
 */
class OcrExtractor
{
    private readonly HonorRowParser $parser;

    /**
     * @param  list<string>  $extraCourseKeywords
     * @param  (callable(int, int): void)|null  $onPage  called after each page with the page number and the total
     */
    public function __construct(
        private readonly PdfTools $pdf,
        private readonly OcrTools $tools,
        array $extraCourseKeywords = [],
        private readonly mixed $onPage = null,
    ) {
        $this->parser = new HonorRowParser($extraCourseKeywords);
    }

    public function extract(string $path): ExtractionResult
    {
        if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true)) {
            return $this->read([$path]);
        }

        $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hge_ocr_'.bin2hex(random_bytes(6));

        if (! mkdir($folder, 0777, true) && ! is_dir($folder)) {
            return ExtractionResult::failed();
        }

        try {
            $images = $this->pdf->rasterize($path, $folder);

            return $images === [] ? ExtractionResult::failed() : $this->read($images);
        } finally {
            foreach (glob($folder.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($folder);
        }
    }

    /**
     * @param  list<string>  $images
     */
    private function read(array $images): ExtractionResult
    {
        $texts = [];

        foreach ($images as $index => $image) {
            $texts[] = $this->tools->recognize($image) ?? '';

            if ($this->onPage !== null) {
                ($this->onPage)($index + 1, count($images));
            }
        }

        $rows = array_map(fn (array $row) => [...$row, 'source' => 'ocr'], $this->parser->parse(implode("\n", $texts)));

        return $rows === [] ? ExtractionResult::failed() : ExtractionResult::ok($rows);
    }
}
