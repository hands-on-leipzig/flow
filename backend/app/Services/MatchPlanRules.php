<?php

namespace App\Services;

/**
 * Hard rules a Future 8+ match plan must meet, derived from the generator:
 * judging round k runs in parallel to match round k − 1 (round 0 = test round).
 *
 * Only source for round count and judging windows; no database access.
 *
 * @phpstan-type MatchRow array{
 *   round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int
 * }
 */
class MatchPlanRules
{
    private const MIN_ROUNDS = 4;

    /** Rounds including the test round; one per judging round. */
    public function rounds(int $teams, int $lanes): int
    {
        return max(self::MIN_ROUNDS, (int) ceil($teams / $lanes));
    }

    public function matchesPerRound(int $teams): int
    {
        return (int) ceil($teams / 2);
    }

    /** Why no plan is possible for this combination, or null. */
    public function problem(int $teams, int $lanes, int $maxScoringRounds): ?string
    {
        $rounds = $this->rounds($teams, $lanes);

        return $rounds > $maxScoringRounds + 1
            ? "Braucht {$rounds} Runden inklusive Testrunde, erlaubt sind ".($maxScoringRounds + 1).'.'
            : null;
    }

    /**
     * Where teams must play because of judging.
     * "now": judged during this round, so from match_no now_from on.
     * "next": judged in the next round, so up to match_no next_to.
     *
     * @return array{
     *   last: int,
     *   first: int,
     *   rounds: array<int, array{now: list<int>, now_from: int, next: list<int>, next_to: int}>
     * }
     */
    public function juryWindows(int $teams, int $lanes): array
    {
        $perRound = $this->matchesPerRound($teams);
        $last = min($perRound, (int) ceil($lanes / 2));
        $first = min($perRound, $lanes === 1 ? 1 : max(2, (int) ceil($lanes / 2)));

        $rounds = [];
        for ($round = 0; $round < $this->rounds($teams, $lanes); $round++) {
            $now = $this->judgedTeams($teams, $lanes, $round);
            // A judging round that is not full has one team per match.
            $count = count($now) === $lanes ? $last : min($perRound, count($now));
            $rounds[$round] = [
                'now' => $now,
                'now_from' => $perRound - $count + 1,
                'next' => $this->judgedTeams($teams, $lanes, $round + 1),
                'next_to' => $first,
            ];
        }

        return ['last' => $last, 'first' => $first, 'rounds' => $rounds];
    }

    /**
     * How often a team may meet the volunteer slot (team 0). Spread evenly: at most once,
     * unless there are more rounds than teams.
     *
     * @return array{min: int, max: int}
     */
    public function volunteerRange(int $teams, int $lanes): array
    {
        if ($teams % 2 === 0) {
            return ['min' => 0, 'max' => 0];
        }
        $rounds = $this->rounds($teams, $lanes);

        return ['min' => intdiv($rounds, $teams), 'max' => (int) ceil($rounds / $teams)];
    }

    /**
     * @param  list<MatchRow>  $matches
     * @return list<string> broken rules in plain German; empty = plan is fine
     */
    public function violations(array $matches, int $teams, int $lanes, int $tables): array
    {
        $violations = [];
        $byRound = [];
        foreach ($matches as $match) {
            $byRound[(int) $match['round']][(int) $match['match_no']] = $match;
        }
        ksort($byRound);

        $rounds = $this->rounds($teams, $lanes);
        if (array_keys($byRound) !== range(0, $rounds - 1)) {
            $violations[] = count($byRound)." Runden inklusive Testrunde statt {$rounds}.";
        }

        $windows = $this->juryWindows($teams, $lanes)['rounds'];
        $volunteer = array_fill(1, $teams, 0);

        foreach ($byRound as $round => $roundMatches) {
            ksort($roundMatches);
            $label = $round === 0 ? 'Testrunde' : "Runde {$round}";
            $played = array_fill(1, $teams, 0);
            $matchOf = [];
            $previousPair = null;
            $pairsRepeat = [];

            foreach ($roundMatches as $matchNo => $match) {
                $pair = [(int) $match['table_1'], (int) $match['table_2']];
                if ($tables === 4 && $pair === $previousPair) {
                    $pairsRepeat[] = $matchNo;
                }
                $previousPair = $pair;

                $team1 = (int) $match['table_1_team'];
                $team2 = (int) $match['table_2_team'];
                foreach ([[$team1, $team2], [$team2, $team1]] as [$team, $opponent]) {
                    if (! isset($played[$team])) {
                        continue; // volunteer slot
                    }
                    $played[$team]++;
                    $matchOf[$team] = $matchNo;
                    if ($opponent === 0) {
                        $volunteer[$team]++;
                    }
                }
            }

            if ($pairsRepeat !== []) {
                $violations[] = "{$label}: 1–2 und 3–4 wechseln sich nicht ab (Match ".implode(', ', $pairsRepeat).').';
            }
            $missing = array_keys($played, 0, true);
            if ($missing !== []) {
                $violations[] = "{$label}: ".$this->teamList($missing).' ohne Match.';
            }
            $double = array_keys(array_filter($played, static fn ($count) => $count > 1));
            if ($double !== []) {
                $violations[] = "{$label}: ".$this->teamList($double).' mehrfach eingesetzt.';
            }

            $window = $windows[$round] ?? null;
            if ($window === null) {
                continue;
            }
            $early = array_filter($window['now'], static fn ($team) => isset($matchOf[$team]) && $matchOf[$team] < $window['now_from']);
            if ($early !== []) {
                $violations[] = "{$label}: ".$this->teamList($early)." bei der Jury, darf erst ab Match {$window['now_from']} spielen.";
            }
            $late = array_filter($window['next'], static fn ($team) => isset($matchOf[$team]) && $matchOf[$team] > $window['next_to']);
            if ($late !== []) {
                $violations[] = "{$label}: ".$this->teamList($late)." danach bei der Jury, darf nur bis Match {$window['next_to']} spielen.";
            }
        }

        // Only meaningful once every team has its matches; empty slots are 0 as well.
        if ($teams % 2 === 1 && $violations === []) {
            ['min' => $min, 'max' => $max] = $this->volunteerRange($teams, $lanes);
            $uneven = array_keys(array_filter($volunteer, static fn ($count) => $count < $min || $count > $max));
            if ($uneven !== []) {
                $violations[] = 'Matches gegen 0 sind nicht gleichmäßig verteilt ('.$this->teamList($uneven).').';
            }
        }

        return $violations;
    }

    /** @return list<int> */
    private function judgedTeams(int $teams, int $lanes, int $round): array
    {
        $first = $round * $lanes + 1;

        return $first > $teams ? [] : range($first, min($teams, $first + $lanes - 1));
    }

    /** @param  array<int, int>  $teams */
    private function teamList(array $teams): string
    {
        return 'Team '.implode(', ', $teams);
    }
}
