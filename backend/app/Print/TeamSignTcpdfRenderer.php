<?php

declare(strict_types=1);

namespace App\Print;

use App\Support\ProgramCatalog;

/**
 * A4 landscape, one page per team, text as large as possible.
 */
final class TeamSignTcpdfRenderer
{
    private const MARGIN = 12.0;

    private const LOGO_ROW_HEIGHT = 24.0;

    private const LOGO_GAP = 6.0;

    /**
     * @param  array{
     *     teams: list<array{name:string,number:string,organization:string,location:string,program_name:string}>,
     *     logos?: list<string>
     * }  $document
     */
    public function render(array $document): string
    {
        $pdf = EventPrintPdf::make('Teamschilder', 'L');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
        $pdf->SetAutoPageBreak(false);

        foreach ($document['teams'] as $team) {
            $pdf->AddPage();
            $width = $pdf->getPageWidth() - (2 * self::MARGIN);

            $this->programLogo($pdf, $team['program_name'], $width);
            $this->fitText($pdf, $team['name'], 42.0, 62.0, $width, 110, 2, $pdf->boldFont);
            // Organization large, then location, then the team number smaller
            $y = 104.0;
            if ($team['organization'] !== '') {
                $this->fitText($pdf, $team['organization'], $y, 22.0, $width, 48, 2, $pdf->regularFont);
                $y += 23.0;
            }
            if ($team['location'] !== '') {
                $this->fitText($pdf, $team['location'], $y, 12.0, $width, 26, 1, $pdf->regularFont);
                $y += 13.0;
            }
            if ($team['number'] !== '') {
                $this->fitText($pdf, $team['number'], $y, 14.0, $width, 30, 1, $pdf->boldFont);
            }
            $this->logoRow($pdf, $document['logos'] ?? [], $width);
        }

        return $pdf->Output('', 'S');
    }

    private function programLogo(EventPrintPdf $pdf, string $programName, float $width): void
    {
        $path = ProgramCatalog::logoPath($programName, 'h');
        if (! is_file($path)) {
            return;
        }
        $pdf->Image($path, self::MARGIN, 10.0, $width, 30.0, '', '', '', true, 300, '', false, false, 0, 'CM');
    }

    /**
     * Centered text in a box, with the largest font size that fits without breaking a word.
     */
    private function fitText(
        EventPrintPdf $pdf,
        string $text,
        float $y,
        float $height,
        float $width,
        int $maxSize,
        int $maxLines,
        string $font,
    ): void {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [''];

        for ($size = $maxSize; $size > 10; $size -= 2) {
            $pdf->SetFont($font, '', $size);
            $widest = max(array_map(fn (string $word) => $pdf->GetStringWidth($word), $words));
            if ($widest > $width - 4.0) {
                continue;
            }
            $lines = $pdf->getNumLines($text, $width);
            if ($lines <= $maxLines && $pdf->getStringHeight($width, $text) <= $height) {
                break;
            }
        }

        $pdf->SetFont($font, '', $size);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->MultiCell($width, $height, $text, 0, 'C', false, 0, self::MARGIN, $y, true, 0, false, true, $height, 'M', true);
    }

    /**
     * Event logos in one centered row, like the footer of the overview sheet.
     *
     * @param  list<string>  $dataUris
     */
    private function logoRow(EventPrintPdf $pdf, array $dataUris, float $width): void
    {
        $logos = [];
        foreach ($dataUris as $uri) {
            if (! preg_match('#^data:([^;]+);base64,(.+)$#s', $uri, $match)) {
                continue;
            }
            $bytes = base64_decode($match[2], true);
            if (! is_string($bytes) || $bytes === '') {
                continue;
            }
            $svg = str_contains($match[1], 'svg');
            $ratio = 1.5;
            $size = $svg ? false : @getimagesizefromstring($bytes);
            if (is_array($size) && $size[1] > 0) {
                $ratio = $size[0] / $size[1];
            }
            $logos[] = ['bytes' => $bytes, 'svg' => $svg, 'ratio' => $ratio];
        }
        if ($logos === []) {
            return;
        }

        $gaps = self::LOGO_GAP * (count($logos) - 1);
        $ratios = array_sum(array_column($logos, 'ratio'));
        $height = min(self::LOGO_ROW_HEIGHT, ($width - $gaps) / $ratios);
        $x = self::MARGIN + ($width - ($ratios * $height + $gaps)) / 2;
        $y = $pdf->getPageHeight() - 10.0 - $height;

        foreach ($logos as $logo) {
            $w = $logo['ratio'] * $height;
            if ($logo['svg']) {
                $pdf->ImageSVG('@'.$logo['bytes'], $x, $y, $w, $height);
            } else {
                $pdf->Image('@'.$logo['bytes'], $x, $y, $w, $height, '', '', '', true, 300);
            }
            $x += $w + self::LOGO_GAP;
        }
    }
}
