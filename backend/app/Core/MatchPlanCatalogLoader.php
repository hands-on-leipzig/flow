<?php

namespace App\Core;

use App\Enums\FirstProgram;
use App\Models\MatchEntry;
use App\Models\MMatch;
use App\Support\Finale;
use App\Support\MatchPlan;
use App\Support\TableFieldLabels;
use RuntimeException;

/**
 * Match list from catalog m_match.
 *
 * Future 8+: catalog is SoT for pairings; the plan's last round is the number of game rounds.
 * Game rounds (without the test round) are part of the key.
 * Without an own plan it uses the one for teams + 1 (the extra team becomes the volunteer slot).
 * Challenge: only with an own plan, see has(); else MatchPlanBuilder.
 * Finale: both programs play the one finale plan (Finale::FIRST_PROGRAM, finale = 1), Challenge up to its last round.
 */
class MatchPlanCatalogLoader
{
    /** Whether m_match holds a plan for exactly this combination. */
    public function has(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): bool
    {
        return $this->maxRoundForKey($program->value, $teams, $lanes, $tables, $gameRounds, $finale) !== null;
    }

    public function load(FirstProgram $program, int $planId, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): MatchPlan
    {
        if ($finale) {
            return $this->loadFinale($program, $planId, $teams, $lanes, $tables);
        }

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

        return $this->store($program, $planId, $rows, $remapVolunteer ? $teams + 1 : null);
    }

    /** The one finale plan; Challenge leaves out the rounds after its last one. */
    private function loadFinale(FirstProgram $program, int $planId, int $teams, int $lanes, int $tables): MatchPlan
    {
        $lastRound = Finale::gameRounds($program);
        $rows = array_values(array_filter(
            $this->rowsForKey(Finale::FIRST_PROGRAM->value, $teams, $lanes, $tables, Finale::GAME_ROUNDS, true),
            static fn ($row) => (int) $row->round <= $lastRound,
        ));

        if ($rows === []) {
            throw new RuntimeException(
                "Kein Finale-Matchplan in m_match für Teams={$teams}, Jurygruppen={$lanes}, Tische={$tables}, Spielrunden=".Finale::GAME_ROUNDS
                .'. Bitte im Admin-Bildschirm „Matchpläne“ unter „Finale“ speichern.'
            );
        }

        return $this->store($program, $planId, $rows, null);
    }

    /**
     * @param  list<object>  $rows
     * @param  int|null  $volunteerTeam  catalog team that becomes the volunteer slot (0)
     */
    private function store(FirstProgram $program, int $planId, array $rows, ?int $volunteerTeam): MatchPlan
    {
        $remapVolunteer = $volunteerTeam !== null;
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
    public function peekMaxRound(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): ?int
    {
        if ($program !== FirstProgram::FUTURE_8) {
            return null;
        }
        if ($finale) {
            return $this->maxRoundForKey(Finale::FIRST_PROGRAM->value, $teams, $lanes, $tables, Finale::GAME_ROUNDS, true);
        }

        $max = $this->maxRoundForKey($program->value, $teams, $lanes, $tables, $gameRounds);
        if ($max === null) {
            $max = $this->maxRoundForKey($program->value, $teams + 1, $lanes, $tables, $gameRounds);
        }

        return $max;
    }

    private function maxRoundForKey(int $programId, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): ?int
    {
        if ($finale) {
            $programId = Finale::FIRST_PROGRAM->value;
        }

        return MMatch::storedPlan($programId, $teams, $lanes, $tables, $gameRounds, $finale)->max('round');
    }

    /**
     * @return list<object>
     */
    private function rowsForKey(int $programId, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): array
    {
        return MMatch::storedPlan($programId, $teams, $lanes, $tables, $gameRounds, $finale)->all();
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
