<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Always exactly one A4 landscape page: QR code(s) on top, event logos fill the rest.
 */
final class QrSheetTcpdfRenderer
{
    private const TOP = 31.0;

    private const BOTTOM = 195.0;

    private const QR = 60.0;

    private const LOGO_GAP = 6.0;

    private const INSTRUCTION_HEIGHT = 24.0;

    /**
     * What render() placed on the page, in millimetres (for the preview on the logo page).
     *
     * @var array{columns:list<array<string,mixed>>,area:?array<string,float>,logos:list<array<string,float>>}
     */
    private array $placed = ['columns' => [], 'area' => null, 'logos' => []];

    /**
     * @param  array{
     *     title_long?:string,
     *     created_at?:string,
     *     link?:string,
     *     plan_qr?:?string,
     *     wifi?:?array{ssid:string,password:string,instruction:string,qr:?string},
     *     logos?:list<string>
     * }  $document
     */
    public function render(array $document): string
    {
        $this->placed = ['columns' => [], 'area' => null, 'logos' => []];
        $pdf = EventPrintPdf::make('Online-Zeitplan', 'L');
        $pdf->loadChrome([
            'title_long' => $document['title_long'] ?? '',
            'created_at' => $document['created_at'] ?? '',
        ]);
        $pdf->sectionSubject = 'Online-Zeitplan';
        $pdf->showQrColumn = false;
        // Position of every element is fixed, so nothing may spill onto a second page
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();

        $margin = EventPrintPdf::MARGIN;
        $width = $pdf->getPageWidth() - (2 * $margin);
        $wifi = $document['wifi'] ?? null;
        $column = $wifi === null ? $width : $width / 2;

        $bottom = $this->qrColumn($pdf, 'Online Zeitplan', $document['plan_qr'] ?? null, $margin, $column);
        $this->line($pdf, (string) ($document['link'] ?? ''), $margin, $bottom, $column, 7.0, 13);
        $bottom += 7.0;

        if ($wifi !== null) {
            $bottom = max($bottom, $this->wifiColumn($pdf, $wifi, $margin + $column, $column));
        }

        $this->logoGrid($pdf, PrintLogo::fromDataUris($document['logos'] ?? []), $bottom + 6.0, $width);

        return $pdf->Output('', 'S');
    }

    /**
     * Where the page puts the QR columns and every logo. Renders the sheet once and throws the PDF away,
     * so the preview can never drift from the printed sheet.
     *
     * @param  array<string, mixed>  $document
     * @return array{page:array{width:float,height:float},columns:list<array<string,mixed>>,area:?array<string,float>,logos:list<array<string,float>>}
     */
    public function layout(array $document): array
    {
        $this->render($document);

        return ['page' => ['width' => 297.0, 'height' => 210.0]] + $this->placed;
    }

    private function qrColumn(EventPrintPdf $pdf, string $heading, ?string $png, float $x, float $width): float
    {
        $this->placed['columns'][] = [
            'heading' => $heading,
            'x' => $x,
            'width' => $width,
            'y' => self::TOP,
            'qr_x' => $x + (($width - self::QR) / 2),
            'qr_y' => self::TOP + 9.0,
            'qr_size' => self::QR,
            'has_qr' => $png !== null,
        ];
        $this->line($pdf, $heading, $x, self::TOP, $width, 8.0, 16, true);
        $y = self::TOP + 9.0;
        if ($png !== null) {
            $pdf->Image('@'.$png, $x + (($width - self::QR) / 2), $y, self::QR, self::QR, 'PNG', '', '', true, 300);
        }

        return $y + self::QR + 1.0;
    }

    /**
     * @param  array{ssid:string,password:string,instruction:string,qr:?string}  $wifi
     */
    private function wifiColumn(EventPrintPdf $pdf, array $wifi, float $x, float $width): float
    {
        $y = $this->qrColumn($pdf, 'Kostenloses WLAN', $wifi['qr'], $x, $width);
        $this->line($pdf, 'SSID: '.$wifi['ssid'], $x, $y, $width, 6.0, 11);
        $password = $wifi['password'] !== '' ? 'Passwort: '.$wifi['password'] : 'Kein Passwort erforderlich';
        $this->line($pdf, $password, $x, $y + 6.0, $width, 6.0, 11);
        $y += 12.0;

        if ($wifi['instruction'] === '') {
            return $y;
        }

        $boxW = 100.0;
        $boxX = $x + (($width - $boxW) / 2);
        $pdf->SetFont($pdf->regularFont, '', 9);
        $height = min(self::INSTRUCTION_HEIGHT, $pdf->getStringHeight($boxW, $wifi['instruction']) + 2.0);
        $pdf->SetDrawColor(204, 204, 204);
        $pdf->Rect($boxX, $y + 1.0, $boxW, $height);
        $pdf->SetDrawColor(0, 0, 0);
        // fitcell shrinks a long text into the box
        $pdf->MultiCell($boxW, $height, $wifi['instruction'], 0, 'L', false, 0, $boxX, $y + 1.0, true, 0, false, true, $height, 'M', true);

        return $y + 1.0 + $height;
    }

    /** One centered line; long texts shrink instead of wrapping. */
    private function line(
        EventPrintPdf $pdf,
        string $text,
        float $x,
        float $y,
        float $width,
        float $height,
        int $size,
        bool $bold = false,
    ): void {
        $pdf->SetFont($bold ? $pdf->boldFont : $pdf->regularFont, '', $size);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetXY($x, $y);
        $pdf->Cell($width, $height, $text, 0, 0, 'C', false, '', 1);
    }

    /**
     * @param  list<array{bytes:string,svg:bool,ratio:float}>  $logos
     */
    private function logoGrid(EventPrintPdf $pdf, array $logos, float $top, float $width): void
    {
        if ($logos === []) {
            return;
        }

        $height = self::BOTTOM - $top;
        $this->placed['area'] = ['x' => EventPrintPdf::MARGIN, 'y' => $top, 'width' => $width, 'height' => $height];
        $rows = $this->bestRowCount($logos, $width, $height);
        $columns = (int) ceil(count($logos) / $rows);
        $cellW = ($width - (self::LOGO_GAP * ($columns - 1))) / $columns;
        $cellH = ($height - (self::LOGO_GAP * ($rows - 1))) / $rows;

        foreach (array_chunk($logos, $columns) as $row => $items) {
            $used = (count($items) * $cellW) + (self::LOGO_GAP * (count($items) - 1));
            $x = EventPrintPdf::MARGIN + (($width - $used) / 2);
            $y = $top + ($row * ($cellH + self::LOGO_GAP));
            foreach ($items as $logo) {
                $h = min($cellH, $cellW / $logo['ratio']);
                $w = $h * $logo['ratio'];
                $this->placed['logos'][] = ['x' => $x + (($cellW - $w) / 2), 'y' => $y + (($cellH - $h) / 2), 'width' => $w, 'height' => $h];
                PrintLogo::draw($pdf, $logo, $x + (($cellW - $w) / 2), $y + (($cellH - $h) / 2), $w, $h);
                $x += $cellW + self::LOGO_GAP;
            }
        }
    }

    /**
     * The row count at which the logos cover the most area.
     *
     * @param  list<array{ratio:float}>  $logos
     */
    private function bestRowCount(array $logos, float $width, float $height): int
    {
        $best = 1;
        $bestArea = 0.0;
        for ($rows = 1; $rows <= count($logos); $rows++) {
            $columns = (int) ceil(count($logos) / $rows);
            $cellW = ($width - (self::LOGO_GAP * ($columns - 1))) / $columns;
            $cellH = ($height - (self::LOGO_GAP * ($rows - 1))) / $rows;
            if ($cellW <= 0 || $cellH <= 0) {
                continue;
            }
            $area = 0.0;
            foreach ($logos as $logo) {
                $h = min($cellH, $cellW / $logo['ratio']);
                $area += $h * $h * $logo['ratio'];
            }
            if ($area > $bestArea) {
                $best = $rows;
                $bestArea = $area;
            }
        }

        return $best;
    }
}
