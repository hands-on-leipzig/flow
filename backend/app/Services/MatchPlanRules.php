<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\Finale;
use App\Support\FutureRounds;

/**
 * Hard rules a stored match plan must meet, derived from the generators:
 * - Future 8+: the number of game rounds is chosen; FutureRounds says which of them run parallel to judging.
 *   Without a number it is the one that applies to plans without a choice.
 * - Challenge: always test round + 3; with 5 or 6 judging rounds, round 2 (and 6) has no matches.
 * Round 0 is the test round and repeats round 1: same match, same table, any order.
 * - Finale (forFinale()): one plan for Challenge and Future, test round + 4. Two judging rounds per game round:
 *   in round k the teams of judging round 2k−1 (judged first) play at the end, those of judging round 2k
 *   (judged afterwards) at the start. Round 4 is played by Future only and has no judging.
 *   Day 1 replays round 2 as test round 2 next to the day-1 jury activity, see finaleRound2Groups().
 *
 * Only source for round count and judging windows; no database access.
 *
 * @phpstan-type MatchRow array{
 *   round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int
 * }
 */
class MatchPlanRules
{
    private const MAX_CHALLENGE_JUDGING_ROUNDS = 6;

    /** The finale plan is stored under Challenge; Future reads the same plan. */
    public const FINALE_FIRST_PROGRAM = Finale::FIRST_PROGRAM;

    /** Finale: game rounds without the test round. */
    public const FINALE_GAME_ROUNDS = Finale::GAME_ROUNDS;

    private const FINALE_JUDGING_PER_ROUND = Finale::JUDGING_PER_GAME_ROUND;

    private const FINALE_JUDGING_ROUNDS = Finale::JUDGING_ROUNDS;

    private bool $finale = false;

    /** The same rules for the one finale plan both programs share. */
    public function forFinale(): static
    {
        $rules = clone $this;
        $rules->finale = true;

        return $rules;
    }

    public function isFinale(): bool
    {
        return $this->finale;
    }

    /** Rounds including the test round. */
    public function rounds(FirstProgram $program, int $teams, int $lanes, ?int $gameRounds = null): int
    {
        if ($this->finale) {
            return self::FINALE_GAME_ROUNDS + 1;
        }

        return count($this->judgingRoundPerRound($program, $teams, $lanes, $gameRounds));
    }

    /** @return list<int|null> judging round that runs in parallel, per match round */
    private function judgingRoundPerRound(FirstProgram $program, int $teams, int $lanes, ?int $gameRounds = null): array
    {
        if ($program === FirstProgram::CHALLENGE) {
            return (int) ceil($teams / $lanes) <= 4 ? [1, 2, 3, 4] : [1, 3, 4, 5];
        }
        $gameRounds = FutureRounds::gameRounds($teams, $lanes, $gameRounds);
        $judgingRounds = FutureRounds::judgingRounds($teams, $lanes);
        $judgingPerRound = FutureRounds::fit($judgingRounds, $gameRounds)
            ? array_flip(FutureRounds::coupling($judgingRounds, $gameRounds))
            : [];

        return array_map(static fn (int $round) => $judgingPerRound[$round] ?? null, range(0, $gameRounds));
    }

    public function matchesPerRound(int $teams): int
    {
        return (int) ceil($teams / 2);
    }

    /** Why no plan is possible for this combination, or null. */
    public function problem(FirstProgram $program, int $teams, int $lanes, int $maxScoringRounds, ?int $gameRounds = null): ?string
    {
        $judgingRounds = (int) ceil($teams / $lanes);
        if ($this->finale) {
            return $judgingRounds === self::FINALE_JUDGING_ROUNDS
                ? null
                : "Das Finale braucht {$judgingRounds} statt ".self::FINALE_JUDGING_ROUNDS.' Juryrunden.';
        }
        if ($program === FirstProgram::CHALLENGE && $judgingRounds > self::MAX_CHALLENGE_JUDGING_ROUNDS) {
            return "Braucht {$judgingRounds} Juryrunden, erlaubt sind ".self::MAX_CHALLENGE_JUDGING_ROUNDS.'.';
        }
        $rounds = $this->rounds($program, $teams, $lanes, $gameRounds);
        if ($rounds > $maxScoringRounds + 1) {
            return "Braucht {$rounds} Runden inklusive Testrunde, erlaubt sind ".($maxScoringRounds + 1).'.';
        }

        return $program === FirstProgram::FUTURE_8 && ! FutureRounds::fit($judgingRounds, $rounds - 1)
            ? "{$judgingRounds} Juryrunden passen nicht zu ".($rounds - 1).' Spielrunden.'
            : null;
    }

    /**
     * Where teams must play because of judging.
     * "now": judged during this round, so from match_no now_from on.
     * "next": judged in the next round, so up to match_no next_to. After a round without judging nobody is
     * in a hurry: the next judging waits for all its matches.
     *
     * @return array{
     *   last: int,
     *   first: int,
     *   rounds: array<int, array{now: list<int>, now_from: int, next: list<int>, next_to: int}>
     * }
     */
    public function juryWindows(FirstProgram $program, int $teams, int $lanes, ?int $gameRounds = null): array
    {
        $perRound = $this->matchesPerRound($teams);
        $last = min($perRound, (int) ceil($lanes / 2));
        $first = min($perRound, $lanes === 1 ? 1 : max(2, (int) ceil($lanes / 2)));

        $rounds = [];
        if ($this->finale) {
            foreach (range(0, self::FINALE_GAME_ROUNDS) as $round) {
                $judged = $round === 0 ? 0 : self::FINALE_JUDGING_PER_ROUND * $round;
                $now = $judged === 0 || $judged > self::FINALE_JUDGING_ROUNDS ? [] : $this->judgedTeams($teams, $lanes, $judged - 1);
                $count = count($now) === $lanes ? $last : min($perRound, count($now));
                $rounds[$round] = [
                    'now' => $now,
                    'now_from' => $perRound - $count + 1,
                    'next' => $now === [] ? [] : $this->judgedTeams($teams, $lanes, $judged),
                    'next_to' => $first,
                ];
            }

            return ['last' => $last, 'first' => $first, 'rounds' => $rounds];
        }
        $judgingPerRound = $this->judgingRoundPerRound($program, $teams, $lanes, $gameRounds);
        foreach ($judgingPerRound as $round => $judgingRound) {
            $now = $judgingRound === null ? [] : $this->judgedTeams($teams, $lanes, $judgingRound);
            $nextWaits = $judgingRound === null
                || (array_key_exists($round + 1, $judgingPerRound) && $judgingPerRound[$round + 1] === null);
            // A judging round that is not full has one team per match.
            $count = count($now) === $lanes ? $last : min($perRound, count($now));
            $rounds[$round] = [
                'now' => $now,
                'now_from' => $perRound - $count + 1,
                'next' => $nextWaits ? [] : $this->judgedTeams($teams, $lanes, $judgingRound + 1),
                'next_to' => $first,
            ];
        }

        return ['last' => $last, 'first' => $first, 'rounds' => $rounds];
    }

    /**
     * Transfer time between two rounds. The Future break between rounds is never shorter than the transfer;
     * the Challenge break may be, so one match in between is needed. Up to 3 matches per round
     * judging leaves enough time.
     */
    public function needsMatchBetweenRounds(FirstProgram $program, int $teams): bool
    {
        // In the finale the programs take turns, so a block of the other program lies between two rounds.
        return ! $this->finale && $program === FirstProgram::CHALLENGE && $this->matchesPerRound($teams) > 3;
    }

    /**
     * Finale: test round 2 on day 1 plays the matches of round 2, in another order, while the day-1 jury
     * activity runs in the order of the day-2 judging rounds; it starts with judging round 4. Judging round 4
     * is busy first and plays last, judging round 5 must be done before its turn and plays first. With a robot
     * check only two matches are early enough, one per table pair. So in round 2 judging round 5 meets judging
     * round 4 never and is spread over as few matches as possible, which take turns on the table pairs.
     *
     * @return array{together: list<int>, apart: list<int>}|null  teams of judging round 5 and 4; null outside the finale
     */
    public function finaleRound2Groups(int $teams, int $lanes): ?array
    {
        return $this->finale
            ? ['together' => $this->judgedTeams($teams, $lanes, 5), 'apart' => $this->judgedTeams($teams, $lanes, 4)]
            : null;
    }

    /**
     * With 5 or 6 Challenge judging rounds, round 3 may start right after the test round.
     *
     * @return list<int> teams that must not play the last match of the test round
     */
    public function notLastInTestRound(FirstProgram $program, int $teams, int $lanes): array
    {
        return $this->skipsJudgingRound2($program, $teams, $lanes) ? $this->judgedTeams($teams, $lanes, 3) : [];
    }

    /**
     * With 5 or 6 Challenge judging rounds, round 2 has no matches. On a stage shared with Future,
     * match round 1 may start right after it.
     *
     * @return list<int> teams that must not play the first match of round 1
     */
    public function notFirstInRound1(FirstProgram $program, int $teams, int $lanes): array
    {
        return $this->skipsJudgingRound2($program, $teams, $lanes) ? $this->judgedTeams($teams, $lanes, 2) : [];
    }

    private function skipsJudgingRound2(FirstProgram $program, int $teams, int $lanes): bool
    {
        return ! $this->finale && ($this->judgingRoundPerRound($program, $teams, $lanes)[1] ?? 0) === 3
            && $this->needsMatchBetweenRounds($program, $teams);
    }

    /**
     * How often a team may meet the volunteer slot (team 0) in scoring rounds. Spread evenly: at most once,
     * unless there are more rounds than teams. The test round only repeats round 1 and does not count.
     *
     * @return array{min: int, max: int}
     */
    public function volunteerRange(FirstProgram $program, int $teams, int $lanes, ?int $gameRounds = null): array
    {
        if ($teams % 2 === 0) {
            return ['min' => 0, 'max' => 0];
        }
        $rounds = $this->rounds($program, $teams, $lanes, $gameRounds) - 1;

        return ['min' => intdiv($rounds, $teams), 'max' => (int) ceil($rounds / $teams)];
    }

    /**
     * @param  list<MatchRow>  $matches
     * @return list<string> broken rules in plain German; empty = plan is fine
     */
    public function violations(FirstProgram $program, array $matches, int $teams, int $lanes, int $tables, ?int $gameRounds = null): array
    {
        $violations = [];
        $byRound = [];
        foreach ($matches as $match) {
            $byRound[(int) $match['round']][(int) $match['match_no']] = $match;
        }
        ksort($byRound);

        $rounds = $this->rounds($program, $teams, $lanes, $gameRounds);
        $complete = array_keys($byRound) === range(0, $rounds - 1);
        if (! $complete) {
            $violations[] = count($byRound)." Runden inklusive Testrunde statt {$rounds}.";
        }

        $windows = $this->juryWindows($program, $teams, $lanes, $gameRounds)['rounds'];
        $volunteer = array_fill(1, $teams, 0);
        $placeOf = []; // [table, opponent] per round and team
        $perRound = $this->matchesPerRound($teams);
        $lastBefore = [];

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
                foreach ([[$team1, $team2, $pair[0]], [$team2, $team1, $pair[1]]] as [$team, $opponent, $table]) {
                    if (! isset($played[$team])) {
                        continue; // volunteer slot
                    }
                    $played[$team]++;
                    $matchOf[$team] = $matchNo;
                    $placeOf[$round][$team] = [$table, $opponent];
                    if ($opponent === 0 && $round > 0) {
                        $volunteer[$team]++;
                    }
                }
            }

            if ($pairsRepeat !== []) {
                $violations[] = "{$label}: 1–2 und 3–4 wechseln sich nicht ab (Match ".implode(', ', $pairsRepeat).').';
            }
            $missing = array_keys($played, 0, true);
            if ($missing !== []) {
                $complete = false;
                $violations[] = "{$label}: ".$this->teamList($missing).' ohne Match.';
            }
            $double = array_keys(array_filter($played, static fn ($count) => $count > 1));
            if ($double !== []) {
                $complete = false;
                $violations[] = "{$label}: ".$this->teamList($double).' mehrfach eingesetzt.';
            }

            if ($this->needsMatchBetweenRounds($program, $teams)) {
                $backToBack = array_intersect($lastBefore, array_keys($matchOf, 1, true));
                if ($backToBack !== []) {
                    $violations[] = "{$label}: ".$this->teamList($backToBack).' im ersten Match, direkt nach dem letzten der Runde davor.';
                }
                $lastBefore = array_keys($matchOf, $perRound, true);
            }
            if ($round === 0) {
                $tooLate = array_intersect($this->notLastInTestRound($program, $teams, $lanes), array_keys($matchOf, $perRound, true));
                if ($tooLate !== []) {
                    $violations[] = "{$label}: ".$this->teamList($tooLate).' darf wegen der Jury nicht im letzten Match spielen.';
                }
            }

            if ($round === 2) {
                array_push($violations, ...$this->finaleRound2Violations($matchOf, $placeOf[2] ?? [], $teams, $lanes));
            }

            if ($round === 1) {
                $tooEarly = array_intersect($this->notFirstInRound1($program, $teams, $lanes), array_keys($matchOf, 1, true));
                if ($tooEarly !== []) {
                    $violations[] = "{$label}: ".$this->teamList($tooEarly).' kommt gerade von der Jury, darf nicht im ersten Match spielen.';
                }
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

        $differs = array_filter(
            range(1, $teams),
            static fn ($team) => isset($placeOf[0][$team], $placeOf[1][$team]) && $placeOf[0][$team] !== $placeOf[1][$team],
        );
        if ($differs !== []) {
            $violations[] = 'Testrunde: '.$this->teamList($differs).' nicht im selben Match am selben Platz wie in Runde 1.';
        }

        // Only meaningful once every team has its matches; empty slots are 0 as well.
        if ($teams % 2 === 1 && $complete) {
            ['min' => $min, 'max' => $max] = $this->volunteerRange($program, $teams, $lanes, $gameRounds);
            $uneven = array_keys(array_filter($volunteer, static fn ($count) => $count < $min || $count > $max));
            if ($uneven !== []) {
                $violations[] = 'Matches gegen 0 sind nicht gleichmäßig verteilt ('.$this->teamList($uneven).').';
            }
        }

        return $violations;
    }

    /**
     * @param  array<int, int>  $matchOf  match number per team
     * @param  array<int, array{0: int, 1: int}>  $place  [table, opponent] per team
     * @return list<string>
     */
    private function finaleRound2Violations(array $matchOf, array $place, int $teams, int $lanes): array
    {
        $groups = $this->finaleRound2Groups($teams, $lanes);
        if ($groups === null) {
            return [];
        }
        $violations = [];
        foreach ($groups['together'] as $team) {
            $opponent = $place[$team][1] ?? 0;
            if (in_array($opponent, $groups['apart'], true)) {
                $violations[] = "Runde 2: Team {$team} spielt gegen Team {$opponent} aus Jurygruppe 4.";
            }
        }
        $pairOf = [];
        foreach ($groups['together'] as $team) {
            if (isset($matchOf[$team], $place[$team])) {
                $pairOf[$matchOf[$team]] = $place[$team][0] <= 2 ? '1–2' : '3–4';
            }
        }
        $allowed = (int) ceil(count($groups['together']) / 2);
        if (count($pairOf) > $allowed) {
            $violations[] = 'Runde 2: Jurygruppe 5 spielt in '.count($pairOf)." statt höchstens {$allowed} Matches.";
        } elseif (max([0, ...array_count_values($pairOf)]) > (int) ceil(count($pairOf) / 2)) {
            $violations[] = 'Runde 2: Jurygruppe 5 spielt nicht abwechselnd an 1–2 und 3–4.';
        }

        return $violations;
    }

    /** @return list<int> */
    private function judgedTeams(int $teams, int $lanes, int $judgingRound): array
    {
        $first = ($judgingRound - 1) * $lanes + 1;

        return $first > $teams ? [] : range($first, min($teams, $first + $lanes - 1));
    }

    /** @param  array<int, int>  $teams */
    private function teamList(array $teams): string
    {
        return 'Team '.implode(', ', $teams);
    }
}
