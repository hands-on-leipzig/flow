<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Room name on the left, what is in the room on the right. One list per day when there are several.
 */
final class RoomOverviewTcpdfRenderer
{
    private const TITLE = 'Raumübersicht';

    /**
     * @param  array{
     *     title_short?:string,
     *     title_long?:string,
     *     created_at?:string,
     *     public_url?:string,
     *     qr_base64?:?string,
     *     wifi_qr_base64?:?string,
     *     days?:array<string, list<array{room:string,entries:list<string>}>>
     * }  $document
     */
    public function render(array $document): string
    {
        $pdf = EventPrintPdf::make(self::TITLE);
        $pdf->loadChrome($document);
        $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
        $pdf->logoPath = null;
        $pdf->noshowSubject = false;
        $pdf->sectionSubject = self::TITLE;
        $pdf->AddPage();

        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $wRoom = 38.0;
        $days = $document['days'] ?? [];
        $byDay = count($days) > 1;

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont($pdf->boldFont, '', 13);
        $pdf->Cell($usable, 8, self::TITLE, 0, 1, 'L');
        $pdf->Ln(2);

        foreach ($days as $day => $rooms) {
            if ($byDay) {
                $pdf->ensureSpace(20.0);
                $pdf->drawDayBand((string) $day);
                $pdf->Ln(1);
            }
            foreach (array_values($rooms) as $index => $room) {
                $text = implode(' · ', $room['entries']);
                $pdf->SetFont($pdf->regularFont, '', 10);
                $h = max(6.0, $pdf->getStringHeight($usable - $wRoom, $text, false, true, '', 1));
                if ($pdf->overflows($h)) {
                    $pdf->AddPage();
                }
                $y = $pdf->GetY();
                if ($index % 2 === 1) {
                    $pdf->SetFillColor(245, 246, 248);
                    $pdf->Rect(EventPrintPdf::MARGIN, $y, $usable, $h, 'F');
                }
                $pdf->SetFont($pdf->boldFont, '', 10);
                $pdf->SetXY(EventPrintPdf::MARGIN, $y);
                $pdf->MultiCell($wRoom, $h, $room['room'], 0, 'L', false, 0);
                $pdf->SetFont($pdf->regularFont, '', 10);
                $pdf->MultiCell($usable - $wRoom, $h, $text, 0, 'L', false, 1);
            }
            $pdf->Ln(3);
        }

        return $pdf->Output('', 'S');
    }
}
