<?php

namespace App\Support\Aton;

use setasign\Fpdi\Fpdi;

/**
 * Stamps a signatory's name and title onto a certificate. The stored split
 * is never changed: the stamped copy is made when it is previewed or printed,
 * so removing a signatory cannot damage the certificate underneath.
 */
class SignatureStamper
{
    /** Distance from the top of the page to the name line, in points. */
    private const TOP = 170;

    private const MARGIN_RIGHT = 20;

    private const BOX_HEIGHT = 20;

    /**
     * The white box that covers any earlier signature and holds the new one,
     * sized to the wider of the two lines and set against the right margin.
     *
     * @return array{x: float, y: float, width: float, height: float}
     */
    public static function box(float $pageWidth, float $nameWidth, float $titleWidth): array
    {
        $width = max($nameWidth, $titleWidth) + 20;

        return ['x' => $pageWidth - $width - self::MARGIN_RIGHT, 'y' => self::TOP - 2, 'width' => $width, 'height' => self::BOX_HEIGHT];
    }

    /**
     * The certificate with the signatory on it, as PDF bytes.
     */
    public static function stamp(string $sourcePath, string $name, string $title): string
    {
        $name = self::latin(mb_strtoupper(trim($name)));
        $title = self::latin(trim($title));

        $pdf = new Fpdi;
        $pages = $pdf->setSourceFile($sourcePath);

        for ($page = 1; $page <= $pages; $page++) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template);
            $pdf->SetAutoPageBreak(false);

            $pdf->SetFont('Arial', 'B', 12);
            $nameWidth = $pdf->GetStringWidth($name);
            $pdf->SetFont('Arial', '', 12);
            $titleWidth = $pdf->GetStringWidth($title);

            $box = self::box((float) $size['width'], $nameWidth, $titleWidth);

            $pdf->SetFillColor(255, 255, 255);
            $pdf->Rect($box['x'], $box['y'], $box['width'], $box['height'], 'F');

            $pdf->SetFont('Arial', 'B', 12);
            $pdf->SetXY($box['x'], self::TOP);
            $pdf->Cell($box['width'], 6, $name, 0, 2, 'C');

            $pdf->SetFont('Arial', '', 12);
            $pdf->SetX($box['x']);
            $pdf->Cell($box['width'], 4, $title, 0, 0, 'C');
        }

        return $pdf->Output('S');
    }

    /**
     * FPDF's built-in fonts take Windows-1252, which has Ñ and the other
     * letters Philippine names use; anything it lacks becomes a question mark.
     */
    private static function latin(string $text): string
    {
        return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    }
}
