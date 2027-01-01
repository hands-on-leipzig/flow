<?php

declare(strict_types=1);

namespace App\Print;

use App\Support\ProgramCatalog;

final class TeamlisteTcpdfRenderer
{
    private bool $dayBands = false;

    /**
     * @param  array{
     *     title_short?:string,
     *     title_long?:string,
     *     created_at?:string,
     *     public_url?:string,
     *     qr_base64?:?string,
     *     wifi_qr_base64?:?string,
     *     check_in_url?:?string,
     *     sections?:list<array<string,mixed>>
     * }  $document
     */
    public function render(array $document): string
    {
        $pdf = EventPrintPdf::make('Teamliste');
        $pdf->loadChrome($document);
        $checkIn = trim((string) ($document['check_in_url'] ?? ''));
        if ($checkIn !== '') {
            // A teaser, so that everyone notices the app; the PIN is not printed
            $pdf->footerHint = "Kennst du schon die Check-In App? Die kann viel mehr als dieses PDF!\nDen PIN kann man in FLOW setzen.";
            $pdf->footerHintQrPng = EventPrintPdf::qrPngFromUrl($checkIn);
        }

        $sections = $document['sections'] ?? [];
        // Day headings for every program as soon as the event has several days (finale): Explore
        // is there on Saturday only and must say so
        $allTimes = [];
        foreach ($sections as $section) {
            if (is_array($section['times'] ?? null)) {
                array_push($allTimes, ...$section['times']);
            }
        }
        $this->dayBands = DayLabel::spansDays(array_map(fn (array $row): string => (string) ($row['day'] ?? ''), $allTimes));
        if ($sections === []) {
            $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
            $pdf->logoPath = null;
            $pdf->noshowSubject = false;
            $pdf->sectionSubject = 'Teamliste';
            $pdf->AddPage();
        }

        foreach ($sections as $section) {
            $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
            $pdf->sectionSubject = 'Teamliste';
            $pdf->noshowSubject = false;
            $pdf->logoPath = null;
            $pdf->AddPage();
            $this->programHeading($pdf, $section);
            $this->importantTimes($pdf, $section['times'] ?? []);
            $this->table($pdf, $section);
        }

        return $pdf->Output('', 'S');
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private function programHeading(EventPrintPdf $pdf, array $section): void
    {
        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $pdf->ensureSpace(10.0);
        $y = $pdf->GetY();
        $x = EventPrintPdf::MARGIN;
        $logo = self::logoFile($section['logo_stem'] ?? null);
        if ($logo !== null) {
            $pdf->Image($logo, $x, $y, 6.0, 6.0, 'PNG');
            $x += 8.0;
        }
        $pdf->SetXY($x, $y);
        $pdf->SetFont($pdf->regularFont, '', 11);
        $pdf->SetTextColor(0, 0, 0);
        $html = (string) ($section['official_name'] ?? $section['display_name'] ?? '');
        $pdf->writeHTMLCell($usable - ($x - EventPrintPdf::MARGIN), 6, $x, $y, $html, 0, 1, false, true, 'L', true);
        $pdf->Ln(2);
    }

    /**
     * @param  list<array{day?:string,time:string,label:string,room?:string}>  $times
     */
    private function importantTimes(EventPrintPdf $pdf, array $times): void
    {
        if ($times === []) {
            return;
        }

        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $wTime = 14.0;
        $wLabel = 75.0;
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->Cell($usable, 5, 'Wichtige Zeiten', 0, 1, 'L');
        $pdf->SetFont($pdf->regularFont, '', 9);
        $byDay = $this->dayBands;
        $currentDay = '';
        foreach ($times as $time) {
            $day = (string) ($time['day'] ?? '');
            if ($byDay && $day !== '' && $day !== $currentDay) {
                $currentDay = $day;
                $pdf->SetFont($pdf->boldFont, '', 9);
                $pdf->Cell($usable, 5, DayLabel::label($day), 0, 1, 'L');
                $pdf->SetFont($pdf->regularFont, '', 9);
            }
            $pdf->Cell($wTime, 4.4, $time['time'], 0, 0, 'L');
            $pdf->Cell($wLabel, 4.4, $time['label'], 0, 0, 'L', false, '', 1);
            $pdf->Cell($usable - $wTime - $wLabel, 4.4, $time['room'] ?? '', 0, 1, 'L', false, '', 1);
        }
        $pdf->Ln(3);
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private function table(EventPrintPdf $pdf, array $section): void
    {
        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $widths = self::columnWidths($usable);
        $headers = [
            'Nummer',
            'Name',
            'Raum',
            (string) ($section['group_header'] ?? 'Jury-Gruppe'),
            'Coaches',
            'Mobil',
            'Coaches',
            'Kinder',
        ];
        $rows = $section['rows'] ?? [];
        $this->columnHeaders($pdf, $usable, $widths, $headers);

        $lastHalf = null;
        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $half = isset($row['half']) ? (int) $row['half'] : null;
            if ($half !== null && $half !== $lastHalf) {
                // Two Explore groups: heading per group, in the colour of the group
                $lastHalf = $half;
                if ($pdf->overflows(6.0 + 6.0)) {
                    $pdf->AddPage();
                    $this->programHeading($pdf, $section);
                    $this->columnHeaders($pdf, $usable, $widths, $headers);
                }
                $this->groupHeading($pdf, $usable, $half);
            }
            $cells = [
                (string) ($row['number'] ?? ''),
                (string) ($row['name'] ?? ''),
                (string) ($row['room'] ?? ''),
                (string) ($row['group'] ?? ''),
                (string) ($row['coaches'] ?? ''),
                (string) ($row['phone'] ?? ''),
                (string) ($row['coach_count'] ?? ''),
                (string) ($row['player_count'] ?? ''),
            ];
            $detail = (string) ($row['detail'] ?? '');
            $h = 6.0;
            $nameH = 6.0;
            foreach ($cells as $i => $text) {
                $font = $i === 1 ? $pdf->boldFont : $pdf->regularFont;
                $pdf->SetFont($font, '', 9);
                $cellH = $pdf->getStringHeight($widths[$i], $text !== '' ? $text : ' ', false, true, '', 1);
                if ($i === 1) {
                    $nameH = max($detail !== '' ? 4.6 : 6.0, $cellH);
                    if ($detail !== '') {
                        // Institution and place in a smaller grey line under the name
                        $pdf->SetFont($pdf->regularFont, '', 7);
                        $cellH = $nameH + $pdf->getStringHeight($widths[$i], $detail, false, true, '', 1);
                    }
                }
                $h = max($h, $cellH);
            }
            if ($pdf->overflows($h)) {
                $pdf->AddPage();
                $this->programHeading($pdf, $section);
                $this->columnHeaders($pdf, $usable, $widths, $headers);
            }

            $startY = $pdf->GetY();
            if ($index % 2 === 1) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect(EventPrintPdf::MARGIN, $startY, $usable, $h, 'F');
            }
            if ($half !== null) {
                [$r, $g, $b] = EventPrintPdf::rgb(ExploreGroups::color($half));
                $pdf->SetFillColor($r, $g, $b);
                $pdf->Rect(EventPrintPdf::MARGIN - 2.2, $startY, 1.2, $h, 'F');
            }

            $x = EventPrintPdf::MARGIN;
            foreach ($cells as $i => $text) {
                $font = $i === 1 ? $pdf->boldFont : $pdf->regularFont;
                $pdf->SetFont($font, '', 9);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->SetXY($x, $startY);
                $pdf->MultiCell($widths[$i], $i === 1 ? $nameH : $h, $text, 0, 'L', false, 0);
                if ($i === 1 && $detail !== '') {
                    $pdf->SetFont($pdf->regularFont, '', 7);
                    $pdf->SetTextColor(107, 114, 128);
                    $pdf->SetXY($x, $startY + $nameH);
                    $pdf->MultiCell($widths[$i], $h - $nameH, $detail, 0, 'L', false, 0);
                    $pdf->SetTextColor(0, 0, 0);
                }
                if ($i === 1 && ! empty($row['noshow']) && $text !== '') {
                    $mid = $startY + ($nameH / 2);
                    $pdf->SetLineWidth(0.4);
                    $pdf->Line($x, $mid, $x + min($widths[$i], $pdf->GetStringWidth($text) + 0.4), $mid);
                    $pdf->SetLineWidth(0.2);
                }
                $x += $widths[$i];
            }
            $pdf->SetY($startY + $h);
        }
    }

    private function groupHeading(EventPrintPdf $pdf, float $usable, int $half): void
    {
        $y = $pdf->GetY();
        [$r, $g, $b] = EventPrintPdf::rgb(ExploreGroups::color($half));
        $pdf->SetFillColor($r, $g, $b);
        $pdf->Rect(EventPrintPdf::MARGIN - 2.2, $y + 0.5, 1.2, 5.0, 'F');
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetXY(EventPrintPdf::MARGIN, $y);
        $pdf->Cell($usable, 6.0, ExploreGroups::label($half), 0, 1, 'L');
    }

    /**
     * @param  list<float>  $widths
     * @param  list<string>  $headers
     */
    private function columnHeaders(EventPrintPdf $pdf, float $usable, array $widths, array $headers): void
    {
        $pdf->SetFont($pdf->boldFont, '', 8);
        $h = 6.0;
        foreach ($headers as $i => $label) {
            $h = max($h, $pdf->getStringHeight($widths[$i], $label, false, true, '', 1));
        }
        $pdf->ensureSpace($h);
        $headerY = $pdf->GetY();
        $pdf->SetFillColor(236, 238, 241);
        $pdf->Rect(EventPrintPdf::MARGIN, $headerY, $usable, $h, 'F');
        $x = EventPrintPdf::MARGIN;
        $pdf->SetTextColor(0, 0, 0);
        foreach ($headers as $i => $label) {
            $pdf->SetXY($x, $headerY);
            $pdf->MultiCell($widths[$i], $h, $label, 0, 'L', false, 0);
            $x += $widths[$i];
        }
        $pdf->SetY($headerY + $h);
        $pdf->SetLineWidth(0.2);
        $pdf->Line(EventPrintPdf::MARGIN, $pdf->GetY(), EventPrintPdf::MARGIN + $usable, $pdf->GetY());
        $pdf->SetFont($pdf->regularFont, '', 9);
    }

    /**
     * @return list<float>
     */
    private static function columnWidths(float $usable): array
    {
        $number = 16.0;
        $room = 18.0;
        $group = 24.0;
        $phone = 24.0;
        $coachCount = 14.0;
        $kids = 12.0;
        $name = 44.0;
        $coaches = $usable - $number - $name - $room - $group - $phone - $coachCount - $kids;

        return [$number, $name, $room, $group, $coaches, $phone, $coachCount, $kids];
    }

    private static function logoFile(mixed $stem): ?string
    {
        if (! is_string($stem) || $stem === '') {
            return null;
        }
        $path = ProgramCatalog::logoPath($stem, 'v');

        return is_file($path) ? $path : null;
    }
}
