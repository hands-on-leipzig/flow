<?php

namespace App\Core;

use App\Enums\FirstProgram;
use App\Models\MatchEntry;
use App\Models\MMatch;
use App\Support\MatchPlan;
use App\Support\TableFieldLabels;
use RuntimeException;

/**
 * Match list from catalog m_match.
 *
 * Future 8+: catalog is SoT for pairings; prepareMain sets f8_j_rounds from max(round)+1 after load.
 * Game rounds (without the test round) are part of the key.
 * Without an own plan it uses the one for teams + 1 (the extra team becomes the volunteer slot).
 * Challenge: only with an own plan, see has(); else and in the finale MatchPlanBuilder.
 */
class MatchPlanCatalogLoader
{
    /** Whether m_match holds a plan for exactly this combination. */
    public function has(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds): bool
    {
        return $this->maxRoundForKey($program->value, $teams, $lanes, $tables, $gameRounds) !== null;
    }

    public function load(FirstProgram $program, int $planId, int $teams, int $lanes, int $tables, int $gameRounds): MatchPlan
    {
        $rows = $this->rowsForKey($program->value, $teams, $lanes, $tables, $gameRounds);
        $remapVolunteer = false;

        $isFuture = $program === FirstProgram::FUTURE_8;
        if ($rows === [] && $isFuture) {
            $rows = $this->rowsForKey($program->value, $teams + 1, $lanes, $tables, $gameRounds);
            $remapVolunteer = $rows !== [];
        }

        if ($rows === []) {
            throw new RuntimeException(
                'Kein '.($isFuture ? 'Future 8+' : 'Challenge')." Matchplan in m_match für Teams={$teams}, Jurygruppen={$lanes}, ".TableFieldLabels::plural($program->value)."={$tables}, Spielrunden={$gameRounds}"
                .($isFuture ? ' (auch nicht Teams+1='.($teams + 1).').' : '.')
            );
        }

        $volunteerTeam = $teams + 1;
        $entries = [];
        foreach ($rows as $row) {
            $team1 = (int) $row->table_1_team;
            $team2 = (int) $row->table_2_team;
            if ($remapVolunteer) {
                if ($team1 === $volunteerTeam) {
                    $team1 = 0;
                }
                if ($team2 === $volunteerTeam) {
                    $team2 = 0;
                }
            }

            $entries[] = [
                'round' => (int) $row->round,
                'match' => (int) $row->match_no,
                'table_1' => (int) $row->table_1,
                'table_2' => (int) $row->table_2,
                'team_1' => $team1,
                'team_2' => $team2,
            ];
        }

        $this->persist($planId, $program->value, $entries);

        return new MatchPlan($program, $entries);
    }

    /**
     * Catalog max(round) for Nachmittag (no live match write).
     * Same key as load: exact teams/lanes/tables/game rounds, else teams+1.
     */
    public function peekMaxRound(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds): ?int
    {
        if ($program !== FirstProgram::FUTURE_8) {
            return null;
        }

        $max = $this->maxRoundForKey($program->value, $teams, $lanes, $tables, $gameRounds);
        if ($max === null) {
            $max = $this->maxRoundForKey($program->value, $teams + 1, $lanes, $tables, $gameRounds);
        }

        return $max;
    }

    private function maxRoundForKey(int $programId, int $teams, int $lanes, int $tables, int $gameRounds): ?int
    {
        return MMatch::storedPlan($programId, $teams, $lanes, $tables, $gameRounds)->max('round');
    }

    /**
     * @return list<object>
     */
    private function rowsForKey(int $programId, int $teams, int $lanes, int $tables, int $gameRounds): array
    {
        return MMatch::storedPlan($programId, $teams, $lanes, $tables, $gameRounds)->all();
    }

    /**
     * Replace live match rows for this plan + program (same scope as MatchPlanBuilder).
     *
     * @param  list<array{round: int, match: int, table_1: int, table_2: int, team_1: int, team_2: int}>  $entries
     */
    private function persist(int $planId, int $programId, array $entries): void
    {
        MatchEntry::where('plan', $planId)
            ->where('first_program', $programId)
            ->delete();

        $data = array_map(function (array $entry) use ($planId, $programId) {
            return [
                'plan' => $planId,
                'first_program' => $programId,
                'round' => $entry['round'],
                'match_no' => $entry['match'],
                'table_1' => $entry['table_1'],
                'table_2' => $entry['table_2'],
                'table_1_team' => $entry['team_1'],
                'table_2_team' => $entry['team_2'],
            ];
        }, $entries);

        if ($data !== []) {
            MatchEntry::insert($data);
        }
    }
}
