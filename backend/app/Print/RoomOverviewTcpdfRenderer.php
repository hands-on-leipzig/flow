<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Room usage as a table: room, time, program, activity. One list per day when there are several.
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
     *     days?:array<string, list<array{room:string,rows:list<array{time:string,program:string,activity:string}>}>>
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
        $widths = [34.0, 24.0, 26.0, $usable - 84.0];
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
            foreach (array_values($rooms) as $roomIndex => $room) {
                foreach (array_values($room['rows']) as $rowIndex => $row) {
                    $cells = [$rowIndex === 0 ? $room['room'] : '', $row['time'], $row['program'], $row['activity']];
                    $pdf->SetFont($pdf->regularFont, '', 9);
                    $h = max(5.2, $pdf->getStringHeight($widths[3], $cells[3], false, true, '', 1));
                    if ($pdf->overflows($h)) {
                        $pdf->AddPage();
                        // The room goes on at the top of the next page
                        $cells[0] = $room['room'];
                    }
                    $y = $pdf->GetY();
                    if ($roomIndex % 2 === 1) {
                        $pdf->SetFillColor(245, 246, 248);
                        $pdf->Rect(EventPrintPdf::MARGIN, $y, $usable, $h, 'F');
                    }
                    $x = EventPrintPdf::MARGIN;
                    foreach ($cells as $i => $text) {
                        $pdf->SetFont($i === 0 ? $pdf->boldFont : $pdf->regularFont, '', 9);
                        $pdf->SetXY($x, $y);
                        $pdf->MultiCell($widths[$i], $h, $text, 0, 'L', false, 0);
                        $x += $widths[$i];
                    }
                    $pdf->SetXY(EventPrintPdf::MARGIN, $y + $h);
                }
            }
            $pdf->Ln(3);
        }

        return $pdf->Output('', 'S');
    }
}
