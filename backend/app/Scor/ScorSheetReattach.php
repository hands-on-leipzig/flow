<?php

namespace App\Scor;

use App\Enums\FirstProgram;
use Illuminate\Support\Facades\DB;

/**
 * Gives referee sheets without a round (their match was replaced by a plan regeneration) the round they were scored in.
 *
 * A generator run writes the Future matches of a plan as one block in a fixed order, so an old match id is
 * base + position in that block. If exactly one base puts every orphaned sheet on a current match its team plays,
 * that position gives the round. Otherwise a team's sheets are matched to its rounds in order, but only when
 * their number equals the team's matches. Everything else is reported and left alone.
 */
final class ScorSheetReattach
{
    /**
     * @return list<array{sheet: int, team: int, team_number: mixed, team_name: mixed, old_match: int, points: int, round: int|null, match: int|null, method: string}>
     */
    public function plan(int $eventId): array
    {
        $orphans = DB::table('scor_sheet')
            ->where('event', $eventId)
            ->where('kind', 'referee')
            ->whereNull('round')
            ->orderBy('match')
            ->orderBy('id')
            ->get(['id', 'team', 'match', 'points']);
        if ($orphans->isEmpty()) {
            return [];
        }

        $matches = $this->currentMatches($eventId);
        $teams = $this->teams($eventId);
        $taken = DB::table('scor_sheet')
            ->where('event', $eventId)
            ->where('kind', 'referee')
            ->whereNotNull('round')
            ->get(['team', 'round'])
            ->mapWithKeys(fn ($sheet) => [$sheet->team.'-'.$sheet->round => true])
            ->all();

        $assigned = $this->byOffset($orphans->all(), $matches);
        $method = 'offset';
        if ($assigned === null) {
            $assigned = $this->byTeamOrder($orphans->all(), $matches);
            $method = 'team-order';
        }

        $rows = [];
        $used = [];
        foreach ($orphans as $sheet) {
            $target = $assigned[(int) $sheet->id] ?? null;
            $why = $target ? $method : 'unresolved';
            if ($target) {
                $key = $sheet->team.'-'.$target['round'];
                if (isset($taken[$key]) || isset($used[$key])) {
                    $target = null;
                    $why = 'conflict';
                } else {
                    $used[$key] = true;
                }
            }
            $team = $teams[(int) $sheet->team] ?? null;
            $rows[] = [
                'sheet' => (int) $sheet->id,
                'team' => (int) $sheet->team,
                'team_number' => $team->team_number_hot ?? null,
                'team_name' => $team->name ?? null,
                'old_match' => (int) $sheet->match,
                'points' => (int) $sheet->points,
                'round' => $target['round'] ?? null,
                'match' => $target['match'] ?? null,
                'method' => $why,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{sheet: int, round: int|null, match: int|null}>  $rows
     */
    public function apply(array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if ($row['round'] === null) {
                continue;
            }
            $count += DB::table('scor_sheet')
                ->where('id', $row['sheet'])
                ->whereNull('round')
                ->update(['round' => $row['round'], 'match' => $row['match']]);
        }

        return $count;
    }

    /**
     * @param  list<object>  $orphans
     * @param  list<array{id: int, round: int, teams: list<int>}>  $matches
     * @return array<int, array{round: int, match: int}>|null
     */
    private function byOffset(array $orphans, array $matches): ?array
    {
        $first = $orphans[0];
        $found = null;
        foreach ($matches as $index => $candidate) {
            if (!in_array((int) $first->team, $candidate['teams'], true)) {
                continue;
            }
            $base = (int) $first->match - $index;
            $assigned = [];
            $seen = [];
            foreach ($orphans as $sheet) {
                $match = $matches[(int) $sheet->match - $base] ?? null;
                $key = $sheet->team.'-'.($match['round'] ?? '');
                if (!$match || !in_array((int) $sheet->team, $match['teams'], true) || isset($seen[$key])) {
                    $assigned = null;
                    break;
                }
                $seen[$key] = true;
                $assigned[(int) $sheet->id] = ['round' => $match['round'], 'match' => $match['id']];
            }
            if ($assigned === null) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = $assigned;
        }

        return $found;
    }

    /**
     * @param  list<object>  $orphans
     * @param  list<array{id: int, round: int, teams: list<int>}>  $matches
     * @return array<int, array{round: int, match: int}>
     */
    private function byTeamOrder(array $orphans, array $matches): array
    {
        $assigned = [];
        foreach (collect($orphans)->groupBy('team') as $teamId => $sheets) {
            $played = collect($matches)
                ->filter(fn (array $match) => in_array((int) $teamId, $match['teams'], true))
                ->sortBy('round')
                ->values();
            if ($played->count() !== $sheets->count() || $played->pluck('round')->unique()->count() !== $played->count()) {
                continue;
            }
            foreach ($sheets->sortBy('match')->values() as $index => $sheet) {
                $assigned[(int) $sheet->id] = ['round' => $played[$index]['round'], 'match' => $played[$index]['id']];
            }
        }

        return $assigned;
    }

    /**
     * Future matches of the current plan in the order the generator wrote them.
     *
     * @return list<array{id: int, round: int, teams: list<int>}>
     */
    private function currentMatches(int $eventId): array
    {
        $planId = DB::table('plan')->where('event', $eventId)->orderByDesc('id')->value('id');
        if (!$planId) {
            return [];
        }
        $teamByNumber = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->where('team_plan.plan', $planId)
            ->where('team.first_program', FirstProgram::FUTURE_8->value)
            ->pluck('team.id', 'team_plan.team_number_plan');

        return DB::table('match')
            ->where('plan', $planId)
            ->where('first_program', FirstProgram::FUTURE_8->value)
            ->orderBy('id')
            ->get(['id', 'round', 'table_1_team', 'table_2_team'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'round' => (int) $row->round,
                'teams' => array_values(array_filter([
                    isset($teamByNumber[$row->table_1_team]) ? (int) $teamByNumber[$row->table_1_team] : null,
                    isset($teamByNumber[$row->table_2_team]) ? (int) $teamByNumber[$row->table_2_team] : null,
                ])),
            ])
            ->all();
    }

    /**
     * @return array<int, object>
     */
    private function teams(int $eventId): array
    {
        $ids = DB::table('scor_sheet')->where('event', $eventId)->pluck('team')->unique()->all();

        return DB::table('team')->whereIn('id', $ids)->get(['id', 'name', 'team_number_hot'])->keyBy('id')->all();
    }
}
