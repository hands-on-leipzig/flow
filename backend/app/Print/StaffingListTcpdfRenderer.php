<?php

declare(strict_types=1);

namespace App\Print;

/**
 * One page per program and kind, one column per group with the names below.
 */
final class StaffingListTcpdfRenderer
{
    private const ROW = 6.0;

    /**
     * @param  array{
     *     title_short?:string,
     *     title_long?:string,
     *     created_at?:string,
     *     public_url?:string,
     *     qr_base64?:?string,
     *     wifi_qr_base64?:?string,
     *     pages?:list<array{title:string,leaders?:array{label:string,names:list<string>},columns:list<array{head:string,names:list<string>}>}>
     * }  $document
     */
    public function render(array $document, string $title): string
    {
        $pdf = EventPrintPdf::make($title);
        $pdf->loadChrome($document);
        $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
        $pdf->logoPath = null;
        $pdf->noshowSubject = false;

        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);

        $pages = array_values($document['pages'] ?? []);
        if ($pages === []) {
            $pdf->sectionSubject = $title;
            $pdf->AddPage();
            $pdf->SetFont($pdf->regularFont, '', 11);
            $pdf->Cell($usable, 8, 'Noch niemand eingeteilt.', 0, 1, 'L');

            return $pdf->Output('', 'S');
        }

        foreach ($pages as $page) {
            $pdf->sectionSubject = $page['title'];
            $pdf->AddPage();
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont($pdf->boldFont, '', 13);
            $pdf->Cell($usable, 8, $page['title'], 0, 1, 'L');
            $leaders = $page['leaders'] ?? null;
            if ($leaders !== null) {
                $names = $leaders['names'] ?? [];
                $pdf->SetFont($pdf->regularFont, '', 10);
                $pdf->Cell($usable, 6, $leaders['label'].': '.($names === [] ? 'noch nicht besetzt' : implode(', ', $names)), 0, 1, 'L');
            }
            $pdf->Ln(3);

            $columns = $page['columns'];
            $count = max(1, count($columns));
            $gap = 3.0;
            $width = ($usable - $gap * ($count - 1)) / $count;
            $rows = max(array_map(fn (array $c) => count($c['names']), $columns) ?: [0]);

            $this->head($pdf, $columns, $width, $gap);
            for ($i = 0; $i < $rows; $i++) {
                if ($pdf->overflows(self::ROW)) {
                    $pdf->AddPage();
                    $this->head($pdf, $columns, $width, $gap);
                }
                $y = $pdf->GetY();
                foreach ($columns as $c => $column) {
                    $x = EventPrintPdf::MARGIN + $c * ($width + $gap);
                    if ($i % 2 === 1) {
                        $pdf->SetFillColor(245, 246, 248);
                        $pdf->Rect($x, $y, $width, self::ROW, 'F');
                    }
                    $pdf->SetFont($pdf->regularFont, '', 10);
                    $pdf->SetTextColor(0, 0, 0);
                    $pdf->SetXY($x, $y);
                    $pdf->Cell($width, self::ROW, $column['names'][$i] ?? '', 0, 0, 'L', false, '', 1);
                }
                $pdf->SetY($y + self::ROW);
            }
        }

        return $pdf->Output('', 'S');
    }

    /**
     * @param  list<array{head:string,names:list<string>}>  $columns
     */
    private function head(EventPrintPdf $pdf, array $columns, float $width, float $gap): void
    {
        $y = $pdf->GetY();
        foreach ($columns as $c => $column) {
            $pdf->SetFont($pdf->boldFont, '', 10);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetXY(EventPrintPdf::MARGIN + $c * ($width + $gap), $y);
            $pdf->Cell($width, 7.0, $column['head'], 'B', 0, 'L', false, '', 1);
        }
        $pdf->SetY($y + 8.0);
    }
}
