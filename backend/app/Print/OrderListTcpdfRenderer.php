<?php

declare(strict_types=1);

namespace App\Print;

/**
 * A plain list: a name on the left, a short text or number on the right.
 */
final class OrderListTcpdfRenderer
{
    /**
     * @param  array{
     *     title_short?:string,
     *     title_long?:string,
     *     created_at?:string,
     *     public_url?:string,
     *     qr_base64?:?string,
     *     wifi_qr_base64?:?string,
     *     rows?:list<array{label:string,count?:int,text?:string}>
     * }  $document
     */
    public function render(array $document, string $title): string
    {
        $pdf = EventPrintPdf::make($title);
        $pdf->loadChrome($document);
        $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
        $pdf->logoPath = null;
        $pdf->noshowSubject = false;
        $pdf->sectionSubject = $title;
        $pdf->AddPage();

        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        // Narrow, so the number stays near its name
        $left = min(110.0, $usable - 40.0);
        $right = 30.0;

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont($pdf->boldFont, '', 13);
        $pdf->Cell($usable, 8, $title, 0, 1, 'L');
        $pdf->Ln(2);

        foreach (array_values($document['rows'] ?? []) as $index => $row) {
            $text = isset($row['count']) ? (string) $row['count'] : (string) ($row['text'] ?? '');
            if ($pdf->overflows(6.0)) {
                $pdf->AddPage();
            }
            $y = $pdf->GetY();
            if ($index % 2 === 1) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect(EventPrintPdf::MARGIN, $y, $usable, 6.0, 'F');
            }
            $pdf->SetFont($pdf->regularFont, '', 10);
            $pdf->SetXY(EventPrintPdf::MARGIN, $y);
            $pdf->Cell($left, 6.0, $row['label'], 0, 0, 'L', false, '', 1);
            $pdf->SetFont($pdf->boldFont, '', 10);
            $pdf->Cell($right, 6.0, $text, 0, 1, isset($row['count']) ? 'R' : 'L');
        }

        return $pdf->Output('', 'S');
    }
}
