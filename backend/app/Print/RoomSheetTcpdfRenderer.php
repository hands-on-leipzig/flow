<?php

declare(strict_types=1);

namespace App\Print;

use App\Support\ProgramCatalog;

final class RoomSheetTcpdfRenderer
{
    private const BAR_TEXT_GAP = 2.6;

    private bool $dayBands = false;

    public const PRIVATE_MARK = 'Nicht öffentlich';

    public const PRIVATE_SUFFIX = ' — Nicht öffentlich';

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
        $pdf = EventPrintPdf::make('Raumpläne');
        $pdf->loadChrome($document);

        $showLogos = (bool) ($document['show_program_logos'] ?? false);
        $sections = $document['sections'] ?? [];
        // Day headings on every sheet as soon as the event has several days (finale): a room
        // used on Saturday only must still say so
        $allRows = [];
        foreach ($sections as $section) {
            if (is_array($section['activities'] ?? null)) {
                array_push($allRows, ...$section['activities']);
            }
        }
        $this->dayBands = DayLabel::spansDays(array_map(fn (array $row): string => (string) ($row['day'] ?? ''), $allRows));
        if ($sections === []) {
            $pdf->colorHex = EventPrintPdf::HOT_ORANGE;
            $pdf->logoPath = null;
            $pdf->noshowSubject = false;
            $pdf->sectionSubject = '';
            $pdf->AddPage();
        }

        foreach ($sections as $section) {
            $pdf->colorHex = (string) ($section['color_hex'] ?? EventPrintPdf::HOT_ORANGE);
            $pdf->sectionSubject = (string) ($section['subject'] ?? '');
            $pdf->noshowSubject = false;
            $pdf->logoPath = null;
            $pdf->AddPage();

            $columns = $section['team_columns'] ?? null;
            if (is_array($columns) && $columns !== []) {
                $this->teamGrid($pdf, $columns);
                if ($pdf->overflows(24.0)) {
                    $pdf->AddPage();
                } else {
                    $pdf->Ln(3);
                }
            }

            $this->activityTable($pdf, $section['activities'] ?? [], $showLogos);
        }

        return $pdf->Output('', 'S');
    }

    /**
     * @param  list<array{program_id?:int,display_name?:string,logo_stem?:?string,teams?:list<array{label?:string,noshow?:bool}>}>  $columns
     */
    private function teamGrid(EventPrintPdf $pdf, array $columns): void
    {
        $n = count($columns);
        if ($n < 1) {
            return;
        }
        $margin = EventPrintPdf::MARGIN;
        $usable = $pdf->getPageWidth() - ($margin * 2);
        $colW = $usable / $n;
        $rowCount = 0;
        foreach ($columns as $column) {
            $rowCount = max($rowCount, count($column['teams'] ?? []));
        }
        $firstH = 6.0;
        if ($rowCount > 0) {
            foreach ($columns as $column) {
                $label = self::entryLabel($column['teams'][0] ?? []);
                $firstH = max($firstH, $pdf->getStringHeight($colW, $label, false, true, '', 1));
            }
        }
        $pdf->ensureSpace(8.0 + $firstH);
        $this->teamHeaders($pdf, $columns, $colW);
        for ($i = 0; $i < $rowCount; $i++) {
            $labels = [];
            $height = 6.0;
            foreach ($columns as $column) {
                $entry = $column['teams'][$i] ?? [];
                $label = self::entryLabel($entry);
                $labels[] = $label;
                $width = $colW - (! empty($entry['color']) ? self::BAR_TEXT_GAP : 0.0);
                $height = max($height, $pdf->getStringHeight($width, $label, false, true, '', 1));
            }
            if ($pdf->overflows($height)) {
                $pdf->AddPage();
                $this->teamHeaders($pdf, $columns, $colW);
            }
            $startY = $pdf->GetY();
            if ($i % 2 === 1) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect($margin, $startY, $usable, $height, 'F');
            }
            foreach ($columns as $c => $column) {
                $x = $margin + ($c * $colW);
                $label = $labels[$c];
                $entry = $column['teams'][$i] ?? [];
                $textX = $x;
                $textW = $colW;
                if (! empty($entry['color']) && $label !== '') {
                    // Colour bar of the Explore group (morning dark blue, afternoon light blue)
                    [$r, $g, $b] = EventPrintPdf::rgb((string) $entry['color']);
                    $pdf->SetFillColor($r, $g, $b);
                    $pdf->Rect($x, $startY + 0.6, 1.2, $height - 1.2, 'F');
                    $textX = $x + self::BAR_TEXT_GAP;
                    $textW = $colW - self::BAR_TEXT_GAP;
                }
                $isHeading = isset($entry['heading']);
                $pdf->SetFont($isHeading ? $pdf->boldFont : $pdf->regularFont, '', $isHeading ? 8.5 : 9);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->SetXY($textX, $startY);
                $pdf->MultiCell($textW, $height, $label, 0, 'L', false, 0);
                if (! empty($entry['noshow']) && $label !== '') {
                    $mid = $startY + ($height / 2);
                    $pdf->SetLineWidth(0.4);
                    $pdf->Line($textX, $mid, $textX + min($pdf->GetStringWidth($label), $textW), $mid);
                    $pdf->SetLineWidth(0.2);
                }
            }
            $pdf->SetY($startY + $height);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function entryLabel(array $entry): string
    {
        return (string) ($entry['label'] ?? $entry['heading'] ?? '');
    }

    /**
     * @param  list<array{program_id?:int,display_name?:string}>  $columns
     */
    private function teamHeaders(EventPrintPdf $pdf, array $columns, float $colW): void
    {
        $y = $pdf->GetY();
        $h = 8.0;
        $pdf->SetFont($pdf->regularFont, '', 9);
        foreach ($columns as $c => $column) {
            $x = EventPrintPdf::MARGIN + ($c * $colW);
            $textX = $x;
            $programId = (int) ($column['program_id'] ?? 0);
            $logo = self::programLogoFile($programId, isset($column['logo_stem']) ? (string) $column['logo_stem'] : null);
            if ($logo !== null) {
                $pdf->Image($logo, $x, $y + 0.5, 7, 7, '', '', '', true, 300, '', false, false, 0, true);
                $textX = $x + 8.5;
            }
            $pdf->SetXY($textX, $y);
            $html = (string) ($column['official_name'] ?? $column['display_name'] ?? '');
            $pdf->writeHTMLCell(max(4.0, $x + $colW - $textX), $h, $textX, $y, $html, 0, 0, false, true, 'L', true);
        }
        $pdf->SetY($y + $h);
    }

    /**
     * @param  list<array{all_day?:bool,day?:string,start?:string,end?:string,program_id?:?int,action?:string,strike?:list<string>,private?:bool}>  $rows
     */
    private function activityTable(EventPrintPdf $pdf, array $rows, bool $showLogos): void
    {
        $margin = EventPrintPdf::MARGIN;
        $usable = $pdf->getPageWidth() - ($margin * 2);
        $wLogo = $showLogos ? 7.0 : 0.0;
        $wStart = $pdf->timeColumnWidth();
        $wEnd = $wStart;
        $wAction = $usable - $wLogo - $wStart - $wEnd;
        $pdf->SetFont($pdf->regularFont, '', 9);

        if ($rows !== []) {
            $first = $rows[0];
            $firstH = self::actionRowHeight(
                $pdf,
                $wAction,
                (string) ($first['action'] ?? ''),
                ! empty($first['private']),
            );
            $pdf->ensureSpace(6.0 + $firstH);
            $this->activityHeader($pdf, $showLogos, $usable, $wLogo, $wStart, $wEnd, $wAction);
        }

        $dayBands = $this->dayBands;
        $currentDay = '';
        foreach ($rows as $index => $row) {
            $day = (string) ($row['day'] ?? '');
            $newDay = $dayBands && $day !== '' && $day !== $currentDay;
            $start = (string) ($row['start'] ?? '');
            $end = (string) ($row['end'] ?? '');
            $action = (string) ($row['action'] ?? '');
            $strike = $row['strike'] ?? [];
            $private = ! empty($row['private']);
            $h = self::actionRowHeight($pdf, $wAction, $action, $private);
            if ($pdf->overflows($h + ($newDay ? EventPrintPdf::DAY_BAND_H : 0.0))) {
                $pdf->AddPage();
                $this->activityHeader($pdf, $showLogos, $usable, $wLogo, $wStart, $wEnd, $wAction);
                // A day that runs on to the next page says so again
                if ($dayBands && ! $newDay && $currentDay !== '') {
                    $pdf->drawDayBand($currentDay, $wLogo);
                }
            }
            if ($newDay) {
                $pdf->drawDayBand($day, $wLogo);
                $currentDay = $day;
            }
            $startY = $pdf->GetY();
            if ($index % 2 === 1) {
                $pdf->SetFillColor(245, 246, 248);
                $pdf->Rect($margin, $startY, $usable, $h, 'F');
            }
            $x = $margin;
            if (! empty($row['group_color'])) {
                // Two Explore groups: bar in the margin, in the colour of the group
                [$r, $g, $b] = EventPrintPdf::rgb((string) $row['group_color']);
                $pdf->SetFillColor($r, $g, $b);
                $pdf->Rect($margin - 2.2, $startY, 1.2, $h, 'F');
            }
            if ($showLogos) {
                $programId = isset($row['program_id']) ? (int) $row['program_id'] : 0;
                $logo = self::programLogoFile($programId, null);
                if ($logo !== null) {
                    $pdf->Image($logo, $x + 0.5, $startY + max(0.0, ($h - 6) / 2), 6, 6, '', '', '', true, 300, '', false, false, 0, true);
                }
                $x += $wLogo;
            }
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetXY($x, $startY);
            $pads = $pdf->applyTimeCellPadding();
            if (! empty($row['all_day'])) {
                $pdf->MultiCell($wStart + $wEnd, $h, 'ganzer Tag', 0, 'L', false, 0);
            } else {
                $pdf->MultiCell($wStart, $h, $start, 0, 'L', false, 0);
                $pdf->SetXY($x + $wStart, $startY);
                $pdf->MultiCell($wEnd, $h, $end, 0, 'L', false, 0);
            }
            $pdf->restoreCellPaddings($pads);
            $actionX = $x + $wStart + $wEnd;
            $pdf->SetXY($actionX, $startY);
            $html = ActionText::html($action, [], $row['volunteer'] ?? []);
            if ($html === null) {
                $pdf->MultiCell($wAction, $h, $action, 0, 'L', false, 0);
            } else {
                $pdf->writeHTMLCell($wAction, $h, $actionX, $startY, $html, 0, 0, false, true, 'L', true);
            }
            if (self::shouldStrike($action, $strike)) {
                self::strikeNames($pdf, $actionX, $startY, $h, $wAction, $action, $strike);
            }
            if ($private) {
                self::writePrivateMark($pdf, $actionX, $startY, $wAction, $action);
            }
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont($pdf->regularFont, '', 9);
            $pdf->SetY($startY + $h);
        }
    }

    private function activityHeader(
        EventPrintPdf $pdf,
        bool $showLogos,
        float $usable,
        float $wLogo,
        float $wStart,
        float $wEnd,
        float $wAction,
    ): void {
        $headerY = $pdf->GetY();
        $margin = EventPrintPdf::MARGIN;
        $pdf->SetFillColor(236, 238, 241);
        $pdf->Rect($margin, $headerY, $usable, 6, 'F');
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont($pdf->boldFont, '', 9);
        $x = $margin;
        if ($showLogos) {
            $x += $wLogo;
        }
        $pdf->SetXY($x, $headerY);
        $pads = $pdf->applyTimeCellPadding();
        $pdf->Cell($wStart, 6, 'Start', 0, 0, 'L');
        $pdf->Cell($wEnd, 6, 'Ende', 0, 0, 'L');
        $pdf->restoreCellPaddings($pads);
        $pdf->Cell($wAction, 6, 'Aktion', 0, 0, 'L');
        $pdf->SetLineWidth(0.2);
        $pdf->Line($margin, $headerY + 6, $margin + $usable, $headerY + 6);
        $pdf->SetFont($pdf->regularFont, '', 9);
        $pdf->SetY($headerY + 6);
    }

    private static function actionRowHeight(EventPrintPdf $pdf, float $wAction, string $action, bool $private): float
    {
        $base = max(6.0, $pdf->getStringHeight($wAction, $action !== '' ? $action : ' ', false, true, '', 1));
        if (! $private) {
            return $base;
        }
        $mark = $action === '' ? self::PRIVATE_MARK : self::PRIVATE_SUFFIX;
        if ($action === '') {
            return max(6.0, $pdf->getStringHeight($wAction, $mark, false, true, '', 1));
        }
        if (self::suffixFitsSameLine($pdf, $wAction, $action, $mark)) {
            return $base;
        }

        return $base + $pdf->getStringHeight($wAction, $mark, false, true, '', 1);
    }

    private static function suffixFitsSameLine(EventPrintPdf $pdf, float $wAction, string $action, string $suffix): bool
    {
        if (method_exists($pdf, 'getNumLines') && $pdf->getNumLines($action, $wAction) > 1) {
            return false;
        }

        return ($pdf->GetStringWidth($action) + $pdf->GetStringWidth($suffix)) <= $wAction;
    }

    private static function writePrivateMark(
        EventPrintPdf $pdf,
        float $x,
        float $y,
        float $width,
        string $action,
    ): void {
        $mark = $action === '' ? self::PRIVATE_MARK : self::PRIVATE_SUFFIX;
        $markH = $pdf->getStringHeight($width, $mark, false, true, '', 1);
        $pdf->SetTextColor(...EventPrintPdf::MARK_RGB);
        $pdf->SetFont($pdf->regularFont, '', 9);
        if ($action !== '' && self::suffixFitsSameLine($pdf, $width, $action, $mark)) {
            $pdf->SetXY($x + $pdf->GetStringWidth($action), $y);
            $pdf->MultiCell($width - $pdf->GetStringWidth($action), $markH, $mark, 0, 'L', false, 0);
        } else {
            $actionH = $action === ''
                ? 0.0
                : $pdf->getStringHeight($width, $action, false, true, '', 1);
            $pdf->SetXY($x, $y + $actionH);
            $pdf->MultiCell($width, $markH, $mark, 0, 'L', false, 0);
        }
        $pdf->SetTextColor(0, 0, 0);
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

    private static function programLogoFile(int $programId, ?string $stem): ?string
    {
        if (! function_exists('public_path')) {
            return null;
        }
        try {
            $key = (is_string($stem) && $stem !== '') ? $stem : ($programId > 0 ? $programId : null);
            if ($key === null) {
                return null;
            }
            $path = ProgramCatalog::logoPath($key, 'v');

            return is_file($path) ? $path : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
