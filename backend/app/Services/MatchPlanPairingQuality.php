<?php

namespace App\Services;

/**
 * Pure pairing quality for catalog (and reusable) match rows.
 * No plan_id, no activities, no q_plan writes.
 *
 * @phpstan-type MatchRow array{
 *   round: int,
 *   match_no?: int,
 *   table_1: int,
 *   table_2: int,
 *   table_1_team: int,
 *   table_2_team: int
 * }
 */
class MatchPlanPairingQuality
{
    /**
     * @param  list<MatchRow>  $matches
     * @return array{
     *   scoring_rounds: list<int>,
     *   match_summary: list<array<string, mixed>>,
     *   meeting_matrix: array{labels: list<int>, cells: list<list<string>>},
     *   q2_ok_count: int,
     *   q3_ok_count: int,
     *   q4_ok_count: int,
     *   teams: int,
     *   tables: int
     * }
     */
    public function evaluate(array $matches, int $teams, int $tablesAvailable): array
    {
        $scoringRounds = $this->scoringRounds($matches);
        $byRound = [];
        foreach ($matches as $match) {
            $round = (int) $match['round'];
            $byRound[$round][] = $match;
        }

        $summary = [];
        $q2Ok = 0;
        $q3Ok = 0;
        $q4Ok = 0;
        $n = count($scoringRounds);
        // 2 tables → goal 2; 4 tables → min(4, N) so 3 rounds max 3, 4+ rounds goal 4
        $targetTables = $n > 0 ? min($tablesAvailable, $n) : 0;

        for ($team = 1; $team <= $teams; $team++) {
            $entry = ['team' => $team];

            $trMatch = $this->findTeamMatch($byRound[0] ?? [], $team);
            $trTable = $trMatch === null ? null : $this->tableForTeam($trMatch, $team);
            $entry['tr_table'] = $trTable;

            $tablesPlayed = [];
            $opponents = [];

            foreach ($scoringRounds as $r) {
                $match = $this->findTeamMatch($byRound[$r] ?? [], $team);
                if ($match === null) {
                    $entry["r{$r}_table"] = null;
                    $entry["r{$r}_opponent"] = null;
                    continue;
                }
                $table = $this->tableForTeam($match, $team);
                $opponent = $this->opponentForTeam($match, $team);
                $entry["r{$r}_table"] = $table;
                $entry["r{$r}_opponent"] = $opponent;
                if ($table !== null) {
                    $tablesPlayed[] = $table;
                }
                // Team 0 is the volunteer slot: the table may even stay empty, so it is no opponent.
                if ($opponent !== null && $opponent !== 0) {
                    $opponents[] = $opponent;
                }
            }

            $distinctTables = count(array_unique($tablesPlayed));
            $distinctOpponents = count(array_unique($opponents));
            $entry['tables'] = $distinctTables;
            $entry['teams'] = $distinctOpponents;

            // A match against team 0 does not lower the goal; more than all other teams is impossible.
            $targetOpponents = max(0, min($n, $teams - 1));

            $q2Pass = $targetTables > 0 && $distinctTables >= $targetTables;
            $q3Pass = $targetOpponents > 0 && $distinctOpponents === $targetOpponents;
            $q4Pass = $trTable !== null
                && isset($entry['r1_table'])
                && $entry['r1_table'] !== null
                && (int) $trTable === (int) $entry['r1_table']
                && $this->opponentForTeam($trMatch, $team) === $entry['r1_opponent'];

            $entry['q2_ok'] = $q2Pass;
            $entry['q3_ok'] = $q3Pass;
            $entry['q4_ok'] = $q4Pass;
            $entry['q2_target'] = $targetTables;
            $entry['q3_target'] = $targetOpponents;

            if ($q2Pass) {
                $q2Ok++;
            }
            if ($q3Pass) {
                $q3Ok++;
            }
            if ($q4Pass) {
                $q4Ok++;
            }

            $summary[] = $entry;
        }

        return [
            'scoring_rounds' => $scoringRounds,
            'match_summary' => $summary,
            'meeting_matrix' => $this->meetingMatrix($matches, $teams, $scoringRounds),
            'q2_ok_count' => $q2Ok,
            'q3_ok_count' => $q3Ok,
            'q4_ok_count' => $q4Ok,
            'teams' => $teams,
            'tables' => $tablesAvailable,
        ];
    }

    /**
     * Q5: pauses, counted as matches between two own matches.
     *
     * stddev covers every single pause of every team, not the team averages:
     * a team with pauses 0 and 10 is not as well off as one with 5 and 5.
     *
     * @param  list<MatchRow>  $matches
     * @param  list<int>|null  $rounds  rounds that count; null = all, including the test round
     * @return array{
     *   teams: array<int, array{gaps: list<int>, avg: float}>,
     *   avg: float,
     *   stddev: float
     * }
     */
    public function pauses(array $matches, int $teams, ?array $rounds = null): array
    {
        if ($rounds !== null) {
            $matches = array_filter($matches, static fn ($m) => in_array((int) $m['round'], $rounds, true));
        }
        usort($matches, static fn ($a, $b) => [(int) $a['round'], (int) $a['match_no']] <=> [(int) $b['round'], (int) $b['match_no']]);

        $lastPlayed = [];
        $gaps = $teams > 0 ? array_fill(1, $teams, []) : [];
        foreach ($matches as $position => $match) {
            foreach (array_unique([(int) $match['table_1_team'], (int) $match['table_2_team']]) as $team) {
                if (! isset($gaps[$team])) {
                    continue; // volunteer slot
                }
                if (isset($lastPlayed[$team])) {
                    $gaps[$team][] = $position - $lastPlayed[$team] - 1;
                }
                $lastPlayed[$team] = $position;
            }
        }

        $byTeam = [];
        foreach ($gaps as $team => $teamGaps) {
            $byTeam[$team] = [
                'gaps' => $teamGaps,
                'avg' => $teamGaps === [] ? 0.0 : array_sum($teamGaps) / count($teamGaps),
            ];
        }

        $all = array_merge(...array_values($gaps));
        if ($all === []) {
            return ['teams' => $byTeam, 'avg' => 0.0, 'stddev' => 0.0];
        }

        $mean = array_sum($all) / count($all);
        $variance = array_sum(array_map(static fn ($gap) => ($gap - $mean) ** 2, $all)) / count($all);

        return ['teams' => $byTeam, 'avg' => $mean, 'stddev' => sqrt($variance)];
    }

    /**
     * @param  list<MatchRow>  $matches
     * @return list<int>
     */
    private function scoringRounds(array $matches): array
    {
        $rounds = [];
        foreach ($matches as $match) {
            $round = (int) $match['round'];
            if ($round >= 1) {
                $rounds[$round] = $round;
            }
        }
        $list = array_values($rounds);
        sort($list);

        return $list;
    }

    /**
     * @param  list<MatchRow>  $roundMatches
     * @return MatchRow|null
     */
    private function findTeamMatch(array $roundMatches, int $team): ?array
    {
        foreach ($roundMatches as $match) {
            if ((int) $match['table_1_team'] === $team || (int) $match['table_2_team'] === $team) {
                return $match;
            }
        }

        return null;
    }

    /**
     * @param  MatchRow  $match
     */
    private function tableForTeam(array $match, int $team): ?int
    {
        if ((int) $match['table_1_team'] === $team) {
            return (int) $match['table_1'];
        }
        if ((int) $match['table_2_team'] === $team) {
            return (int) $match['table_2'];
        }

        return null;
    }

    /**
     * @param  MatchRow  $match
     */
    private function opponentForTeam(array $match, int $team): ?int
    {
        if ((int) $match['table_1_team'] === $team) {
            return (int) $match['table_2_team'];
        }
        if ((int) $match['table_2_team'] === $team) {
            return (int) $match['table_1_team'];
        }

        return null;
    }

    /**
     * Meeting matrix including volunteer slot 0.
     *
     * @param  list<MatchRow>  $matches
     * @param  list<int>  $scoringRounds
     * @return array{labels: list<int>, cells: list<list<string>>}
     *         cells[i][j] for labels[i] vs labels[j] (labels are 0…teams)
     */
    private function meetingMatrix(array $matches, int $teams, array $scoringRounds): array
    {
        $labels = range(0, $teams);
        $cells = [];
        foreach ($labels as $a) {
            foreach ($labels as $b) {
                $cells[$a][$b] = [];
            }
        }

        $scoringSet = array_fill_keys($scoringRounds, true);

        foreach ($matches as $match) {
            $round = (int) $match['round'];
            if (! isset($scoringSet[$round])) {
                continue;
            }
            $t1 = (int) $match['table_1_team'];
            $t2 = (int) $match['table_2_team'];
            if ($t1 < 0 || $t2 < 0 || $t1 > $teams || $t2 > $teams) {
                continue;
            }
            $cells[$t1][$t2][] = $round;
            $cells[$t2][$t1][] = $round;
        }

        $matrix = [];
        foreach ($labels as $a) {
            $row = [];
            foreach ($labels as $b) {
                if ($a === $b) {
                    $row[] = '';
                    continue;
                }
                $rounds = array_values(array_unique($cells[$a][$b]));
                sort($rounds);
                $row[] = implode(',', $rounds);
            }
            $matrix[] = $row;
        }

        return [
            'labels' => $labels,
            'cells' => $matrix,
        ];
    }
}
