<?php

namespace App\Support\Hge\Extraction;

use Smalot\PdfParser\Parser;

/**
 * Reads a PDF's own text layer (no AI, no OCR) and parses it into rows. Fast
 * and free, but only for PDFs that have a text layer: a scan has none, and a
 * password-protected or damaged file cannot be read at all. Either way the
 * answer is a plain failure, never an exception.
 */
class TextExtractor
{
    private readonly HonorRowParser $parser;

    /**
     * @param  list<string>  $extraCourseKeywords  the administrator's OCR course keywords
     */
    public function __construct(array $extraCourseKeywords = [])
    {
        $this->parser = new HonorRowParser($extraCourseKeywords);
    }

    public function extract(string $path): ExtractionResult
    {
        try {
            $text = (new Parser)->parseFile($path)->getText();
        } catch (\Throwable $e) {
            logger()->warning('HGE text layer could not be read: '.$e->getMessage());

            return ExtractionResult::failed();
        }

        $rows = array_map(fn (array $row) => [...$row, 'source' => 'text'], $this->parser->parse($text));

        return $rows === [] ? ExtractionResult::failed() : ExtractionResult::ok($rows);
    }
}
