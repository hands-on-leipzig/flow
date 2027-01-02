<?php

namespace App\Export\Admin;

use App\Enums\FirstProgram;
use App\Export\Spreadsheet\SpreadsheetColumn;
use App\Export\Spreadsheet\SpreadsheetColumnType;
use App\Export\Spreadsheet\SpreadsheetDocument;
use App\Export\Spreadsheet\SpreadsheetSheet;
use App\Export\Spreadsheet\SpreadsheetSource;
use DateTimeInterface;

/** Same columns in the same order as the page, one row per program; cells with several values get a column each. */
final class PlanQualitySpreadsheetSource implements SpreadsheetSource
{
    /** @param  list<array{event: array<string, mixed>, program: array<string, mixed>}>  $rows */
    public function __construct(
        private readonly array $rows,
        private readonly DateTimeInterface|string|null $date = null,
    ) {}

    public function document(): SpreadsheetDocument
    {
        $number = SpreadsheetColumnType::Number;
        $columns = [
            new SpreadsheetColumn('rp', 'RP'),
            new SpreadsheetColumn('date', 'Datum', SpreadsheetColumnType::Day),
            new SpreadsheetColumn('event', 'Event'),
            new SpreadsheetColumn('program', 'Programm'),
            new SpreadsheetColumn('teams', 'Teams', $number),
            new SpreadsheetColumn('lanes', 'Spuren', $number),
            new SpreadsheetColumn('tables', 'Tische / Felder', $number),
            new SpreadsheetColumn('rounds', 'Runden', $number),
            new SpreadsheetColumn('alliance', 'Allianzgespräch'),
            new SpreadsheetColumn('check', 'Robot-Check'),
            new SpreadsheetColumn('duration', 'Dauer (Min.)', $number),
            new SpreadsheetColumn('status', 'Stand'),
            new SpreadsheetColumn('q1', 'Transfer ok', $number),
            new SpreadsheetColumn('q4', 'Testrunde ok', $number),
            new SpreadsheetColumn('q2', 'Tische / Felder ok', $number),
            new SpreadsheetColumn('q2_score', 'Tische / Felder (%)', $number),
            new SpreadsheetColumn('q3', 'Gegner ok', $number),
            new SpreadsheetColumn('q3_score', 'Gegner (%)', $number),
            new SpreadsheetColumn('q5_avg', 'Abstand', $number),
            new SpreadsheetColumn('q5_stddev', 'Abstand Streuung', $number),
        ];

        return new SpreadsheetDocument(
            'Plan Qualität',
            $this->date,
            [new SpreadsheetSheet('Plan Qualität', $columns, array_map($this->row(...), $this->rows))],
        );
    }

    /**
     * @param  array{event: array<string, mixed>, program: array<string, mixed>}  $row
     * @return list<mixed>
     */
    private function row(array $row): array
    {
        ['event' => $event, 'program' => $program] = $row;
        $q = $program['q_plan'];
        $head = [
            $event['regional_partner_name'] ?? '',
            $event['event_date'] ?? '',
            $event['event_name'],
            $program['label'],
        ];
        if ($q === null) {
            return [...$head, null, null, null, null, '', '', null, $this->status($program), null, null, null, null, null, null, null, null];
        }
        // One flag with two meanings, see the two columns below.
        $check = (bool) $q['r_robot_check'];
        $future = $program['first_program'] === FirstProgram::FUTURE_8->value;

        return [
            ...$head,
            $q['c_teams'],
            $q['j_lanes'],
            $q['r_tables'],
            $q['j_rounds'],
            $future ? ($check ? 'G' : 'I') : '–',
            $future ? '–' : ($check ? 'An' : 'Aus'),
            $q['q6_duration'],
            $this->status($program),
            $q['q1_ok_count'],
            $q['q4_ok_count'],
            $q['q2_ok_count'],
            $q['q2_score_avg'],
            $q['q3_ok_count'],
            $q['q3_score_avg'],
            $q['q5_idle_avg'],
            $q['q5_idle_stddev'],
        ];
    }

    /** @param  array<string, mixed>  $program */
    private function status(array $program): string
    {
        if ($program['stale']) {
            return $program['stale_reason'] === 'missing' ? 'Ungeprüft' : 'Veraltet';
        }

        return match ($program['q_plan']['evaluation_status'] ?? null) {
            'not_evaluable' => 'Nicht auswertbar',
            'incomplete' => 'Plan unvollständig',
            default => 'Aktuell',
        };
    }
}
