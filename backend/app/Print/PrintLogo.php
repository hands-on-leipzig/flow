<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Event logos (data URIs from PdfLayoutService) for TCPDF sheets.
 */
final class PrintLogo
{
    private const SVG_RATIO = 1.5;

    /**
     * @param  list<string>  $dataUris
     * @return list<array{bytes:string,svg:bool,ratio:float}>
     */
    public static function fromDataUris(array $dataUris): array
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
            $ratio = self::SVG_RATIO;
            $size = $svg ? false : @getimagesizefromstring($bytes);
            if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
                $ratio = $size[0] / $size[1];
            }
            $logos[] = ['bytes' => $bytes, 'svg' => $svg, 'ratio' => (float) $ratio];
        }

        return $logos;
    }

    /**
     * @param  array{bytes:string,svg:bool,ratio:float}  $logo
     */
    public static function draw(\TCPDF $pdf, array $logo, float $x, float $y, float $w, float $h): void
    {
        if ($logo['svg']) {
            $pdf->ImageSVG('@'.$logo['bytes'], $x, $y, $w, $h);
        } else {
            $pdf->Image('@'.$logo['bytes'], $x, $y, $w, $h, '', '', '', true, 300);
        }
    }
}
