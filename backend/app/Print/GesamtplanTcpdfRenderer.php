<?php

declare(strict_types=1);

namespace App\Print;

use App\Support\ProgramCatalog;

final class GesamtplanTcpdfRenderer
{
    private const DAY_BAND_H = 6.0;

    public const ACCESS_MARK = 'Nicht barrierefrei';

    public const ACCESS_SUFFIX = ' — Nicht barrierefrei';

    /** @var array<int, string> program id => logo file; the plan has hundreds of rows */
    private array $logoPaths = [];

    /**
     * @param  array{
     *     title_short?:string,
     *     title_long?:string,
     *     created_at?:string,
     *     public_url?:string,
     *     qr_base64?:?string,
     *     wifi_qr_base64?:?string,
     *     show_program_logos?:bool,
     *     sections?:list<array<string,mixed>>
     * }  $document
     */
    public function render(array $document): string
    {
        $pdf = EventPrintPdf::make('Gesamtplan');
        $pdf->loadChrome($document);
        $showLogos = (bool) ($document['show_program_logos'] ?? false);

        $sections = $document['sections'] ?? [];
        if ($sections === []) {
            $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
            $pdf->logoPath = null;
            $pdf->noshowSubject = false;
            $pdf->sectionSubject = 'Gesamtplan';
            $pdf->AddPage();
        }

        foreach ($sections as $section) {
            $pdf->colorHex = (string) ($section['color_hex'] ?? EventPrintPdf::HOT_ORANGE);
            $pdf->sectionSubject = (string) ($section['subject'] ?? 'Gesamtplan');
            $pdf->noshowSubject = false;
            $pdf->logoPath = null;
            $pdf->AddPage();

            $ablauf = $section['ablauf'] ?? [];
            // Day headings only when the sheet spans several days (finale)
            $dayBands = DayLabel::spansDays(array_map(
                fn (array $row): string => (string) ($row['day'] ?? ''),
                array_merge(
                    is_array($ablauf) ? $ablauf : [],
                    is_array($section['zusaetzlich'] ?? null) ? $section['zusaetzlich'] : [],
                ),
            ));
            if (is_array($ablauf) && $ablauf !== []) {
                $this->table($pdf, 'Ablauf', $ablauf, $showLogos, $dayBands);
            }
            if (isset($section['zusaetzlich']) && is_array($section['zusaetzlich']) && $section['zusaetzlich'] !== []) {
                if (is_array($ablauf) && $ablauf !== []) {
                    $pdf->Ln(3);
                }
                $this->table($pdf, 'Zusätzlich', $section['zusaetzlich'], $showLogos, $dayBands);
            }
            if (isset($section['hinweise']) && is_array($section['hinweise']) && $section['hinweise'] !== []) {
                $pdf->Ln(3);
                $this->hintsTable($pdf, $section['hinweise']);
            }
        }

        return $pdf->Output('', 'S');
    }

    /**
     * @param  list<array{day?:string,start?:string,end?:string,program_id?:int,room?:string,action?:string,strike?:list<string>,italic?:list<string>}>  $rows
     */
    private function table(EventPrintPdf $pdf, string $heading, array $rows, bool $showLogos, bool $dayBands = false): void
    {
        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $wLogo = $showLogos ? 7.0 : 0.0;
        $wStart = $pdf->timeColumnWidth();
        $wEnd = $wStart;
        $wRoom = 39.0;
        $wAction = $usable - $wLogo - $wStart - $wEnd - $wRoom;

        $firstH = 6.0;
        if ($rows !== []) {
            $firstRoom = (string) ($rows[0]['room'] ?? '');
            $firstAction = (string) ($rows[0]['action'] ?? '');
            $firstH = max(
                6.0,
                $pdf->getStringHeight($wRoom, $firstRoom, false, true, '', 1),
                $pdf->getStringHeight($wAction, $firstAction, false, true, '', 1),
            );
        }
        $pdf->ensureSpace(12.0 + $firstH);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($usable, 6, $heading, 0, 1, 'L');
        $this->columnHeaders($pdf, $usable, $wLogo, $wStart, $wEnd, $wRoom, $wAction);

        $pdf->SetFont($pdf->regularFont, '', 9);
        $currentDay = '';
        foreach ($rows as $index => $row) {
            $day = (string) ($row['day'] ?? '');
            $newDay = $dayBands && $day !== '' && $day !== $currentDay;
            $start = (string) ($row['start'] ?? '');
            $end = (string) ($row['end'] ?? '');
            $room = (string) ($row['room'] ?? '');
            $action = (string) ($row['action'] ?? '');
            $strike = $row['strike'] ?? [];
            $italic = $row['italic'] ?? [];

            $hRoom = $pdf->getStringHeight($wRoom, $room, false, true, '', 1);
            $hAction = $pdf->getStringHeight($wAction, $action, false, true, '', 1);
            $h = max(6.0, $hRoom, $hAction);
            if ($pdf->overflows($h + ($newDay ? self::DAY_BAND_H : 0.0))) {
                $pdf->AddPage();
                $this->columnHeaders($pdf, $usable, $wLogo, $wStart, $wEnd, $wRoom, $wAction);
                // A day that runs on to the next page says so again
                if ($dayBands && ! $newDay && $currentDay !== '') {
                    $this->dayBand($pdf, $usable, $wLogo, $currentDay);
                }
                $pdf->SetFont($pdf->regularFont, '', 9);
            }
            if ($newDay) {
                $this->dayBand($pdf, $usable, $wLogo, $day);
                $currentDay = $day;
            }

            $startY = $pdf->GetY();
            $stripe = $index % 2 === 1;
            if ($stripe) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect(EventPrintPdf::MARGIN, $startY, $usable, $h, 'F');
            }

            $x = EventPrintPdf::MARGIN + $wLogo;
            if ($showLogos) {
                $this->programIcon($pdf, (int) ($row['program_id'] ?? 0), EventPrintPdf::MARGIN, $startY, $h);
            }

            $pdf->SetXY($x, $startY);
            $pads = $pdf->applyTimeCellPadding();
            $pdf->MultiCell($wStart, $h, $start, 0, 'L', false, 0);
            $pdf->SetXY($x + $wStart, $startY);
            $pdf->MultiCell($wEnd, $h, $end, 0, 'L', false, 0);
            $pdf->restoreCellPaddings($pads);
            $pdf->SetXY($x + $wStart + $wEnd, $startY);
            $pdf->MultiCell($wRoom, $h, $room, 0, 'L', false, 0);
            $this->writeAction($pdf, $x + $wStart + $wEnd + $wRoom, $startY, $h, $wAction, $action, $italic);

            if (self::shouldStrike($action, $strike)) {
                self::strikeNames($pdf, $x + $wStart + $wEnd + $wRoom, $startY, $h, $wAction, $action, $strike);
            }

            $pdf->SetFont($pdf->regularFont, '', 9);
            $pdf->SetY($startY + $h);
        }
    }

    private function dayBand(EventPrintPdf $pdf, float $usable, float $wLogo, string $day): void
    {
        $y = $pdf->GetY();
        $pdf->SetFillColor(222, 226, 231);
        $pdf->Rect(EventPrintPdf::MARGIN, $y, $usable, self::DAY_BAND_H, 'F');
        $pdf->SetXY(EventPrintPdf::MARGIN + $wLogo, $y);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pads = $pdf->applyTimeCellPadding();
        $pdf->Cell($usable - $wLogo, self::DAY_BAND_H, DayLabel::label($day), 0, 1, 'L');
        $pdf->restoreCellPaddings($pads);
        $pdf->SetFont($pdf->regularFont, '', 9);
    }

    private function columnHeaders(
        EventPrintPdf $pdf,
        float $usable,
        float $wLogo,
        float $wStart,
        float $wEnd,
        float $wRoom,
        float $wAction,
    ): void {
        $headerY = $pdf->GetY();
        $pdf->SetFillColor(236, 238, 241);
        $pdf->Rect(EventPrintPdf::MARGIN, $headerY, $usable, 6, 'F');
        $pdf->SetXY(EventPrintPdf::MARGIN + $wLogo, $headerY);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pads = $pdf->applyTimeCellPadding();
        $pdf->Cell($wStart, 6, 'Start', 0, 0, 'L');
        $pdf->Cell($wEnd, 6, 'Ende', 0, 0, 'L');
        $pdf->restoreCellPaddings($pads);
        $pdf->Cell($wRoom, 6, 'Raum', 0, 0, 'L');
        $pdf->Cell($wAction, 6, 'Aktion', 0, 1, 'L');
        $pdf->SetLineWidth(0.2);
        $pdf->Line(EventPrintPdf::MARGIN, $pdf->GetY(), EventPrintPdf::MARGIN + $usable, $pdf->GetY());
    }

    /**
     * Joint activities (program 0) stay without an icon, like on the room sheets.
     */
    private function programIcon(EventPrintPdf $pdf, int $programId, float $x, float $y, float $h): void
    {
        if ($programId < 1) {
            return;
        }
        $path = $this->logoPaths[$programId] ??= ProgramCatalog::logoPath($programId, 'v');
        if (is_file($path)) {
            $pdf->Image($path, $x + 0.5, $y + max(0.0, ($h - 6) / 2), 6, 6, '', '', '', true, 300, '', false, false, 0, true);
        }
    }

    /**
     * @param  list<array{room?:string,hint?:string,inaccessible?:bool}>  $rows
     */
    private function hintsTable(EventPrintPdf $pdf, array $rows): void
    {
        $usable = $pdf->getPageWidth() - (EventPrintPdf::MARGIN * 2);
        $wRoom = 39.0;
        $wHint = $usable - $wRoom;

        $firstH = 6.0;
        if ($rows !== []) {
            $firstH = self::hintRowHeight($pdf, $wRoom, $wHint, $rows[0]);
        }
        $pdf->ensureSpace(6.0 + $firstH);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($usable, 6, 'Hinweise zu den Räumen', 0, 1, 'L');

        $pdf->SetFont($pdf->regularFont, '', 9);
        foreach ($rows as $index => $row) {
            $room = (string) ($row['room'] ?? '');
            $hint = (string) ($row['hint'] ?? '');
            $inaccessible = ! empty($row['inaccessible']);
            $h = self::hintRowHeight($pdf, $wRoom, $wHint, $row);
            if ($pdf->overflows($h)) {
                $pdf->AddPage();
                $pdf->SetFont($pdf->regularFont, '', 9);
            }

            $startY = $pdf->GetY();
            if ($index % 2 === 1) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect(EventPrintPdf::MARGIN, $startY, $usable, $h, 'F');
            }
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetXY(EventPrintPdf::MARGIN, $startY);
            $pdf->MultiCell($wRoom, $h, $room, 0, 'L', false, 0);
            $hintX = EventPrintPdf::MARGIN + $wRoom;
            $pdf->SetXY($hintX, $startY);
            $pdf->MultiCell($wHint, $h, $hint, 0, 'L', false, 0);
            if ($inaccessible) {
                self::writeAccessMark($pdf, $hintX, $startY, $wHint, $hint);
            }
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont($pdf->regularFont, '', 9);
            $pdf->SetY($startY + $h);
        }
    }

    /**
     * @param  array{room?:string,hint?:string,inaccessible?:bool}  $row
     */
    private static function hintRowHeight(EventPrintPdf $pdf, float $wRoom, float $wHint, array $row): float
    {
        $room = (string) ($row['room'] ?? '');
        $hint = (string) ($row['hint'] ?? '');
        $display = $hint;
        if (! empty($row['inaccessible'])) {
            $display = $hint === '' ? self::ACCESS_MARK : $hint.self::ACCESS_SUFFIX;
        }

        return max(
            6.0,
            $pdf->getStringHeight($wRoom, $room !== '' ? $room : ' ', false, true, '', 1),
            $pdf->getStringHeight($wHint, $display !== '' ? $display : ' ', false, true, '', 1),
        );
    }

    private static function writeAccessMark(
        EventPrintPdf $pdf,
        float $x,
        float $y,
        float $width,
        string $hint,
    ): void {
        $mark = $hint === '' ? self::ACCESS_MARK : self::ACCESS_SUFFIX;
        $pdf->SetTextColor(...EventPrintPdf::MARK_RGB);
        $pdf->SetFont($pdf->regularFont, '', 9);
        if ($hint !== '') {
            $pdf->SetXY($x + $pdf->GetStringWidth($hint), $y);
            $pdf->MultiCell($width - $pdf->GetStringWidth($hint), 6, $mark, 0, 'L', false, 0);
        } else {
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, 6, $mark, 0, 'L', false, 0);
        }
        $pdf->SetTextColor(0, 0, 0);
    }

    /**
     * @param  list<string>  $italic
     */
    private function writeAction(
        EventPrintPdf $pdf,
        float $x,
        float $y,
        float $h,
        float $width,
        string $action,
        array $italic,
    ): void {
        $parts = self::italicParts($action, $italic);
        $needsItalic = false;
        foreach ($parts as $part) {
            if ($part['italic'] && $part['text'] !== '') {
                $needsItalic = true;
                break;
            }
        }

        $pdf->SetFont($pdf->regularFont, '', 9);
        if (! $needsItalic) {
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, $h, $action, 0, 'L', false, 1);

            return;
        }

        $html = '';
        foreach ($parts as $part) {
            $text = htmlspecialchars($part['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= $part['italic'] ? '<i>'.$text.'</i>' : $text;
        }
        $pdf->writeHTMLCell($width, $h, $x, $y, $html, 0, 0, false, true, 'L', true);
    }

    /**
     * @param  list<string>  $italic
     * @return list<array{text: string, italic: bool}>
     */
    private static function italicParts(string $action, array $italic): array
    {
        $names = [];
        foreach ($italic as $name) {
            if (is_string($name) && $name !== '' && str_contains($action, $name) && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        if ($action === '' || $names === []) {
            return [['text' => $action, 'italic' => false]];
        }

        $parts = [['text' => $action, 'italic' => false]];
        foreach ($names as $name) {
            $next = [];
            foreach ($parts as $part) {
                if ($part['italic'] || ! str_contains($part['text'], $name)) {
                    $next[] = $part;

                    continue;
                }
                $pos = mb_strpos($part['text'], $name);
                if ($pos === false) {
                    $next[] = $part;

                    continue;
                }
                $before = mb_substr($part['text'], 0, $pos);
                $after = mb_substr($part['text'], $pos + mb_strlen($name));
                if ($before !== '') {
                    $next[] = ['text' => $before, 'italic' => false];
                }
                $next[] = ['text' => $name, 'italic' => true];
                if ($after !== '') {
                    $next[] = ['text' => $after, 'italic' => false];
                }
            }
            $parts = $next;
        }

        return $parts;
    }

    /**
     * @param  list<string>  $strike
     */
    private static function shouldStrike(string $action, array $strike): bool
    {
        if ($action === '') {
            return false;
        }
        foreach ($strike as $name) {
            if (is_string($name) && $name !== '' && str_contains($action, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $strike
     */
    private static function strikeNames(
        EventPrintPdf $pdf,
        float $x,
        float $y,
        float $h,
        float $width,
        string $action,
        array $strike,
    ): void {
        $mid = $y + ($h / 2);
        $pdf->SetLineWidth(0.4);
        $names = [];
        foreach ($strike as $name) {
            if (is_string($name) && $name !== '' && str_contains($action, $name) && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $singleLine = method_exists($pdf, 'getNumLines') ? $pdf->getNumLines($action, $width) <= 1 : true;
        if (! $singleLine || $names === []) {
            $pdf->Line($x, $mid, $x + $width, $mid);
            $pdf->SetLineWidth(0.2);

            return;
        }

        foreach ($names as $name) {
            $pos = mb_strpos($action, $name);
            if ($pos === false) {
                continue;
            }
            $prefix = mb_substr($action, 0, $pos);
            $start = $x + $pdf->GetStringWidth($prefix);
            $pdf->Line($start, $mid, $start + $pdf->GetStringWidth($name), $mid);
        }
        $pdf->SetLineWidth(0.2);
    }
}
