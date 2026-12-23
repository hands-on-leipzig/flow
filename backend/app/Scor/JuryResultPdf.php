<?php

namespace App\Scor;

use App\Enums\FirstProgram;
use App\Services\TeamJuryAssignmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * The official Future jury sheets, filled from the stored digital scores.
 * Every sheet keeps its own page of the original PDF: Projekt, Technisches Design, Juryfeedback.
 */
final class JuryResultPdf
{
    public const TEMPLATE = 'pdf/scor/future-8-jury-2026-27.pdf';

    private const PAGE_PROJECT = 1;
    private const PAGE_DESIGN = 2;
    private const PAGE_FEEDBACK = 3;

    /** Centre of the box for Ausbaufähig, Gut, Sehr gut, Herausragend. */
    private const BOX_X = [1 => 274.65, 2 => 339.15, 3 => 403.75, 4 => 450.45];
    private const BOX = 13.3;

    /** Top and bottom of the ten criterion rows. Both rubric pages share them. */
    private const ROWS = [
        [276.4, 309.3], [309.3, 342.2],
        [361.5, 394.4], [394.4, 427.3], [427.3, 460.2],
        [479.6, 512.5], [512.5, 545.4], [545.4, 578.3],
        [597.6, 630.5], [630.5, 663.4],
    ];

    /** Space right of the HERAUSRAGEND box for the reason. */
    private const REASON = [459.5, 574.0];

    /** Empty cell left of the level heads, used to say a category was not judged. */
    private const ABSENT = [36.5, 238.5, 205.0, 18.0];

    /** Projekt, Technisches Design, Grundwerte: top and bottom of the writing area. */
    private const FEEDBACK_ROWS = [[266.9, 361.9], [384.0, 482.0], [504.1, 604.3]];
    private const FEEDBACK_COLS = [[36.0, 298.8], [298.8, 575.5]];

    /** Value cells in the head: x, width. */
    private const HEAD = ['number' => [70.0, 45.5], 'name' => [163.0, 128.0], 'group' => [339.0, 28.5]];
    private const HEAD_Y = 64.2;
    private const HEAD_H = 11.5;

    private const FONT = 'freesans';
    private const INK = [28, 25, 23];

    public function forTeam(int $eventId, object $team, string $eventName): string
    {
        return $this->render($this->viewData($eventId, $team, $eventName));
    }

    /**
     * @param  array{rubrics: list<array<string, mixed>>, feedback: list<array<string, mixed>>, teamNumber: string, teamName: string, juryGroup: string}  $data
     */
    public function render(array $data): string
    {
        $path = resource_path(self::TEMPLATE);
        if (!is_file($path)) {
            throw new \RuntimeException('Die Vorlage der Jury-Bewertungsbögen fehlt.');
        }

        $pdf = new Fpdi('P', 'pt');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->SetTitle('Jurybewertung '.trim($data['teamNumber'].' '.$data['teamName']));
        $pdf->SetCreator('FLOW SCORE');
        $pdf->setSourceFile($path);

        $rubrics = $this->rubricsByPage($data['rubrics']);
        $overflow = [];
        foreach ([self::PAGE_PROJECT, self::PAGE_DESIGN, self::PAGE_FEEDBACK] as $page) {
            $this->templatePage($pdf, $page);
            $this->head($pdf, $data);
            if ($page === self::PAGE_FEEDBACK) {
                $overflow = array_merge($overflow, $this->feedbackPage($pdf, $data['feedback']));
            } elseif (isset($rubrics[$page])) {
                $overflow = array_merge($overflow, $this->rubricPage($pdf, $page, $rubrics[$page]));
            }
        }
        if ($overflow !== []) {
            $this->overflowPage($pdf, $data, $overflow);
        }

        return $pdf->Output('', 'S');
    }

    private function templatePage(Fpdi $pdf, int $page): void
    {
        $template = $pdf->importPage($page);
        $size = $pdf->getTemplateSize($template);
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($template);
    }

    /**
     * @param  list<array<string, mixed>>  $rubrics
     * @return array<int, array<string, mixed>>
     */
    private function rubricsByPage(array $rubrics): array
    {
        $pages = [];
        foreach ($rubrics as $index => $rubric) {
            $title = mb_strtolower((string) $rubric['title']);
            $page = match (true) {
                str_contains($title, 'projekt') => self::PAGE_PROJECT,
                str_contains($title, 'design') => self::PAGE_DESIGN,
                default => $index === 0 ? self::PAGE_PROJECT : self::PAGE_DESIGN,
            };
            $pages[$page] ??= $rubric;
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function head(Fpdi $pdf, array $data): void
    {
        $values = [
            'number' => (string) $data['teamNumber'],
            'name' => (string) $data['teamName'],
            'group' => (string) $data['juryGroup'],
        ];
        foreach ($values as $key => $text) {
            [$x, $w] = self::HEAD[$key];
            $this->fitLine($pdf, $text, $x, self::HEAD_Y, $w, self::HEAD_H, 10.0, 6.0, 'B');
        }
    }

    /**
     * @param  array<string, mixed>  $rubric
     * @return list<array{title: string, text: string}>
     */
    private function rubricPage(Fpdi $pdf, int $page, array $rubric): array
    {
        if ($rubric['disabled']) {
            [$x, $y, $w, $h] = self::ABSENT;
            $pdf->SetTextColor(...self::INK);
            $pdf->SetFont(self::FONT, 'B', 10);
            $pdf->MultiCell($w, $h, 'Diese Kategorie wurde nicht bewertet.', 0, 'L', false, 1, $x, $y, true, 0, false, false, $h, 'M');

            return [];
        }

        $rows = [];
        foreach ($rubric['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $rows[] = $row;
            }
        }

        $overflow = [];
        foreach ($this->slots($page, $rows) as $slot => $row) {
            [$top, $bottom] = self::ROWS[$slot];
            $level = $row['level'];
            if (!isset(self::BOX_X[$level])) {
                continue;
            }
            $this->cross($pdf, self::BOX_X[$level], ($top + $bottom) / 2);
            if ($level !== 4 || $row['comment'] === '') {
                continue;
            }
            [$left, $right] = self::REASON;
            $fits = $this->fitBlock($pdf, $row['comment'], $left, $top + 1.5, $right - $left, $bottom - $top - 3, 7.0, 5.0);
            if (!$fits) {
                $this->fitBlock($pdf, 'Begründung auf der letzten Seite.', $left, $top + 1.5, $right - $left, $bottom - $top - 3, 6.5, 5.0, 'I');
                $overflow[] = [
                    'title' => 'Bewertung '.$rubric['title'].' · HERAUSRAGEND · '.$row['text'],
                    'text' => $row['comment'],
                ];
            }
        }

        return $overflow;
    }

    /**
     * Each stored row goes to the template row with the same criterion.
     * A row the template does not know takes the next free row in order.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function slots(int $page, array $rows): array
    {
        $catalog = FutureJuryCatalog::sections()[$page === self::PAGE_PROJECT ? 0 : 1]['items'];
        $known = [];
        foreach ($catalog as $index => $item) {
            $known[$this->key((string) $item['label'])] = $index;
        }

        $slots = [];
        $rest = [];
        foreach ($rows as $row) {
            $index = $known[$this->key((string) $row['text'])] ?? null;
            if ($index !== null && !isset($slots[$index])) {
                $slots[$index] = $row;
            } else {
                $rest[] = $row;
            }
        }
        foreach ($rest as $row) {
            for ($index = 0; $index < count(self::ROWS) && isset($slots[$index]); $index++);
            if ($index < count(self::ROWS)) {
                $slots[$index] = $row;
            }
        }
        ksort($slots);

        return $slots;
    }

    /**
     * @param  list<array<string, mixed>>  $feedback
     * @return list<array{title: string, text: string}>
     */
    private function feedbackPage(Fpdi $pdf, array $feedback): array
    {
        $overflow = [];
        foreach ($feedback as $index => $block) {
            $title = mb_strtolower((string) $block['title']);
            $row = match (true) {
                str_contains($title, 'projekt') => 0,
                str_contains($title, 'design') => 1,
                str_contains($title, 'grundwert') => 2,
                default => $index,
            };
            if (!isset(self::FEEDBACK_ROWS[$row])) {
                continue;
            }
            [$top, $bottom] = self::FEEDBACK_ROWS[$row];
            $cells = [
                ['Anerkennung', $block['disabled'] ? '' : (string) $block['praise']],
                ['Empfehlungen', $block['disabled'] ? '' : (string) $block['next']],
            ];
            foreach ($cells as $column => [$label, $text]) {
                [$left, $right] = self::FEEDBACK_COLS[$column];
                $x = $left + 5;
                $y = $top + 4;
                $w = $right - $left - 10;
                $h = $bottom - $top - 8;
                if ($block['disabled']) {
                    $this->fitBlock($pdf, 'Nicht bewertet.', $x, $y, $w, $h, 9.0, 9.0, 'I');
                    continue;
                }
                if ($text === '') {
                    continue;
                }
                if (!$this->fitBlock($pdf, $text, $x, $y, $w, $h, 9.0, 6.0)) {
                    $this->fitBlock($pdf, 'Fortsetzung auf der letzten Seite.', $x, $y, $w, $h, 8.0, 8.0, 'I');
                    $overflow[] = ['title' => $block['title'].' · '.$label, 'text' => $text];
                }
            }
        }

        return $overflow;
    }

    /**
     * Text too long for its field on the original sheet.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{title: string, text: string}>  $overflow
     */
    private function overflowPage(Fpdi $pdf, array $data, array $overflow): void
    {
        $pdf->AddPage('P', [612.0, 792.0]);
        $pdf->SetMargins(36, 40, 36);
        $pdf->SetAutoPageBreak(true, 40);
        $pdf->SetTextColor(...self::INK);
        $pdf->SetFont(self::FONT, 'B', 14);
        $pdf->SetXY(36, 40);
        $pdf->Cell(0, 18, 'Fortsetzung', 0, 1);
        $pdf->SetFont(self::FONT, '', 9);
        $pdf->Cell(0, 14, trim('Team '.$data['teamNumber'].' '.$data['teamName'].' · Jurygruppe '.$data['juryGroup']), 0, 1);
        foreach ($overflow as $entry) {
            $pdf->Ln(8);
            $pdf->SetFont(self::FONT, 'B', 9);
            $pdf->MultiCell(0, 0, $entry['title'], 0, 'L');
            $pdf->Ln(2);
            $pdf->SetFont(self::FONT, '', 9);
            $pdf->MultiCell(0, 0, $entry['text'], 0, 'L');
        }
    }

    private function cross(Fpdi $pdf, float $x, float $y): void
    {
        $half = self::BOX / 2 - 2.6;
        $pdf->SetLineStyle(['width' => 1.6, 'cap' => 'round', 'color' => self::INK]);
        $pdf->Line($x - $half, $y - $half, $x + $half, $y + $half);
        $pdf->Line($x - $half, $y + $half, $x + $half, $y - $half);
    }

    private function fitLine(Fpdi $pdf, string $text, float $x, float $y, float $w, float $h, float $max, float $min, string $style = ''): void
    {
        if ($text === '') {
            return;
        }
        $pdf->SetTextColor(...self::INK);
        $size = $max;
        do {
            $pdf->SetFont(self::FONT, $style, $size);
            $width = $pdf->GetStringWidth($text);
            $size -= 0.5;
        } while ($width > $w && $size >= $min);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $h, $text, 0, 0, 'L', false, '', 1, false, 'T', 'M');
    }

    /**
     * Write the text into the box, smaller if needed. False if it does not fit even at the smallest size.
     */
    private function fitBlock(Fpdi $pdf, string $text, float $x, float $y, float $w, float $h, float $max, float $min, string $style = ''): bool
    {
        $pdf->SetTextColor(...self::INK);
        for ($size = $max; $size >= $min; $size -= 0.5) {
            $pdf->SetFont(self::FONT, $style, $size);
            $pdf->setCellHeightRatio(1.15);
            if ($pdf->getStringHeight($w, $text) <= $h) {
                $pdf->MultiCell($w, 0, $text, 0, 'L', false, 1, $x, $y, true, 0, false, false, $h, 'T');

                return true;
            }
        }

        return false;
    }

    private function key(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    /**
     * @param  list<object>  $items
     * @param  array{values?: array<string, mixed>, comments?: array<string, string>, texts?: array<string, string>, disabled_sections?: list<int>}  $answers
     * @return array{rubrics: list<array<string, mixed>>, feedback: list<array<string, mixed>>}
     */
    public function compose(array $items, array $answers): array
    {
        $values = $answers['values'] ?? [];
        $comments = $answers['comments'] ?? [];
        $texts = $answers['texts'] ?? [];
        $disabled = array_map('intval', $answers['disabled_sections'] ?? []);

        $rubrics = [];
        $feedback = [];
        foreach ($items as $item) {
            $sectionId = (int) $item->section_id;
            if (($item->section_kind ?? '') === 'feedback') {
                if (!isset($feedback[$sectionId])) {
                    $feedback[$sectionId] = [
                        'title' => $this->feedbackTitle((string) $item->section_title),
                        'praise' => '',
                        'next' => '',
                        'disabled' => in_array($sectionId, $disabled, true),
                    ];
                }
                $text = trim((string) ($texts[(string) $item->id] ?? ''));
                if ($feedback[$sectionId]['praise'] === '') {
                    $feedback[$sectionId]['praise'] = $text;
                } else {
                    $feedback[$sectionId]['next'] = $text;
                }
                continue;
            }
            if (($item->section_kind ?? '') !== 'rubric') {
                continue;
            }
            if (!isset($rubrics[$sectionId])) {
                $rubrics[$sectionId] = [
                    'title' => (string) $item->section_title,
                    'disabled' => in_array($sectionId, $disabled, true),
                    'groups' => [],
                ];
            }
            $config = $this->decode($item->config ?? null);
            $group = (string) ($config['group'] ?? '');
            if (!isset($rubrics[$sectionId]['groups'][$group])) {
                $rubrics[$sectionId]['groups'][$group] = ['title' => $group, 'rows' => []];
            }
            $level = $values[(string) $item->id] ?? null;
            $level = is_numeric($level) ? (int) $level : null;
            $rubrics[$sectionId]['groups'][$group]['rows'][] = [
                'text' => (string) $item->label,
                'core' => (bool) $item->core_value,
                'level' => $level,
                'comment' => trim((string) ($comments[(string) $item->id] ?? '')),
            ];
        }

        return [
            'rubrics' => array_map(function (array $section): array {
                $section['groups'] = array_values($section['groups']);

                return $section;
            }, array_values($rubrics)),
            'feedback' => array_values($feedback),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(int $eventId, object $team, string $eventName): array
    {
        $season = (int) (DB::table('event')->where('id', $eventId)->value('season') ?? 0);
        $items = [];
        $answers = ['values' => [], 'comments' => [], 'texts' => [], 'disabled_sections' => []];
        if ($season > 0 && Schema::hasTable('scor_form')) {
            try {
                $formId = app(ScorFormStore::class)->formId($season, 'jury');
                $items = app(ScorFormStore::class)->itemsFor($formId);
            } catch (ScorAccessException) {
                $items = [];
            }
        }
        if (Schema::hasTable('scor_sheet')) {
            $sheet = DB::table('scor_sheet')
                ->where('event', $eventId)
                ->where('kind', 'jury')
                ->where('team', $team->id)
                ->where('match', 0)
                ->first();
            $decoded = json_decode((string) ($sheet->answers ?? ''), true);
            if (is_array($decoded)) {
                $answers = $decoded;
            }
        }

        return array_merge($this->compose($items, $answers), [
            'eventName' => $eventName,
            'teamNumber' => (string) ($team->team_number_hot ?? ''),
            'teamName' => (string) ($team->name ?? ''),
            'juryGroup' => $this->juryGroup($eventId, (int) $team->id),
        ]);
    }

    private function juryGroup(int $eventId, int $teamId): string
    {
        if (!Schema::hasTable('plan') || !Schema::hasTable('team_plan') || !Schema::hasTable('activity')) {
            return '–';
        }
        $planId = DB::table('plan')->where('event', $eventId)->orderByDesc('id')->value('id');
        if (!$planId) {
            return '–';
        }
        $slot = DB::table('team_plan')->where('plan', $planId)->where('team', $teamId)->value('team_number_plan');
        if ($slot === null) {
            return '–';
        }
        $lane = (new TeamJuryAssignmentService())->assignmentsForProgram((int) $planId, FirstProgram::FUTURE_8->value)[(int) $slot] ?? null;

        return $lane ? (string) $lane : '–';
    }

    private function feedbackTitle(string $sectionTitle): string
    {
        $title = mb_strtolower($sectionTitle);
        if (str_contains($title, 'projekt')) {
            return 'Feedback zum Projekt';
        }
        if (str_contains($title, 'design')) {
            return 'Feedback zum technischen Design';
        }

        return 'Feedback zu den Grundwerten';
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $config): array
    {
        if (is_array($config)) {
            return $config;
        }
        $decoded = json_decode((string) $config, true);

        return is_array($decoded) ? $decoded : [];
    }
}
