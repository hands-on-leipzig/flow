<?php

namespace App\Scor;

use App\Enums\FirstProgram;
use App\Print\GotenbergChromium;
use App\Services\TeamJuryAssignmentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The three official Future jury sheets, filled from the stored digital scores.
 */
final class JuryResultPdf
{
    public function __construct(private GotenbergChromium $gotenberg) {}

    public function forTeam(int $eventId, object $team, string $eventName): string
    {
        $html = $this->html($eventId, $team, $eventName);
        if ($this->gotenberg->configured()) {
            return $this->gotenberg->convertDocument($html);
        }

        return Pdf::loadHTML($html)->setPaper('a4')->output();
    }

    public function html(int $eventId, object $team, string $eventName): string
    {
        return view('pdf.scor.jury-sheets', $this->viewData($eventId, $team, $eventName))->render();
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
            'levels' => FutureJuryCatalog::columns(),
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
