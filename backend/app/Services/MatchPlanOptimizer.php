<?php

namespace App\Services;

/**
 * Searches a (nearly) optimal Future 8+ match plan by swapping teams within a round
 * (simulated annealing). No database access.
 *
 * Phase 1: hard rules, then opponents (Q3), tables (Q2), test round (Q4).
 * Phase 2: spread of pauses (Q5) without giving up anything from phase 1.
 *
 * Slots of a round: match index = slot >> 1, side = slot & 1.
 */
class MatchPlanOptimizer
{
    /** Phase 1 weights; the order matters, see compare(). */
    private const WEIGHT_RULE = 60;

    private const WEIGHT_OPPONENT = 6;

    private const WEIGHT_TABLE = 3;

    private const WEIGHT_TEST_ROUND = 2;

    /** Steps per phase 1 run before it starts over from a new random plan. */
    private const PHASE_1_STEPS = 100_000;

    /** One in this many phase 1 steps changes the table pair a round starts with. */
    private const FLIP_EVERY = 100;

    /** Share of the time limit that phase 1 may use at most. */
    private const PHASE_1_SHARE = 0.7;

    private int $teams;

    private int $rounds;

    private int $perRound;

    private int $targetOpponents;

    private int $targetTables;

    /** @var array{min: int, max: int} */
    private array $volunteerRange;

    /** @var list<list<int>> first table of each match, per round */
    private array $baseTable;

    /** Whether a round may start with either table pair without changing how often each pair is used. */
    private bool $pairsFlippable;

    /** @var list<array<int, array{0: int, 1: int}>> allowed match indexes [from, to] per round and team */
    private array $window;

    /** @var list<list<int>> team per slot, per round; teams + 1 = volunteer */
    private array $slots;

    /** @var list<array<int, int>> slot per team, per round */
    private array $slotOf;

    public function __construct(
        private readonly MatchPlanRules $rules,
        private readonly MatchPlanPairingQuality $pairingQuality,
    ) {}

    /**
     * @return list<array{round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int}>
     */
    public function optimize(int $teams, int $lanes, int $tables, float $seconds = 10.0, ?int $seed = null): array
    {
        mt_srand($seed ?? random_int(0, PHP_INT_MAX >> 32));
        $this->prepare($teams, $lanes, $tables);

        $start = microtime(true);
        $goal = $this->bestPossiblePhase1();
        $bestCost = PHP_INT_MAX;
        $best = null;
        $bestTables = null;
        do {
            $this->shuffle();
            [$cost, $slots, $baseTable] = $this->phase1($goal, $start + $seconds * self::PHASE_1_SHARE);
            if ($cost < $bestCost) {
                $bestCost = $cost;
                $best = $slots;
                $bestTables = $baseTable;
            }
        } while ($bestCost > $goal && microtime(true) < $start + $seconds * self::PHASE_1_SHARE);

        $this->load($best);
        $this->baseTable = $bestTables;

        return $this->toMatches($this->phase2($bestCost, $start + $seconds));
    }

    /**
     * Quality of a plan in the order that counts; smaller is better at the first difference:
     * broken rules, teams that miss opponents (Q3), tables (Q2), test round (Q4), spread of pauses (Q5).
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array{0: int, 1: int, 2: int, 3: int, 4: float}
     */
    public function rank(array $matches, int $teams, int $lanes, int $tables): array
    {
        $pairing = $this->pairingQuality->evaluate($matches, $teams, $tables);

        return [
            count($this->rules->violations($matches, $teams, $lanes, $tables)),
            $teams - $pairing['q3_ok_count'],
            $teams - $pairing['q2_ok_count'],
            $teams - $pairing['q4_ok_count'],
            round($this->pairingQuality->pauses($matches, $teams)['stddev'], 2),
        ];
    }

    private function prepare(int $teams, int $lanes, int $tables): void
    {
        $this->teams = $teams;
        $this->rounds = $this->rules->rounds($teams, $lanes);
        $this->perRound = $this->rules->matchesPerRound($teams);
        $this->targetOpponents = min($this->rounds - 1, $teams - 1);
        $this->targetTables = min($tables, $this->rounds - 1);
        $this->volunteerRange = $this->rules->volunteerRange($teams, $lanes);

        $windows = $this->rules->juryWindows($teams, $lanes)['rounds'];
        $this->baseTable = [];
        $this->pairsFlippable = $tables === 4 && $this->perRound % 2 === 0;
        $this->window = [];
        for ($round = 0; $round < $this->rounds; $round++) {
            // 4 tables: pairs alternate. With an odd number of matches one pair is used once more,
            // so scoring rounds take turns; the test round equals round 1 (Q4).
            $offset = $round <= 1 ? 0 : ($round - 1) % 2;
            for ($match = 0; $match < $this->perRound; $match++) {
                $this->baseTable[$round][$match] = $tables === 4 && ($match + $offset) % 2 === 1 ? 2 : 0;
            }

            $this->window[$round] = array_fill(1, $teams + 1, [0, $this->perRound - 1]);
            foreach ($windows[$round]['now'] as $team) {
                $this->window[$round][$team][0] = $windows[$round]['now_from'] - 1;
            }
            foreach ($windows[$round]['next'] as $team) {
                $this->window[$round][$team][1] = $windows[$round]['next_to'] - 1;
            }
        }
    }

    /** With an odd team count one team per scoring round plays against the volunteer and misses an opponent. */
    private function bestPossiblePhase1(): int
    {
        $scoringRounds = $this->rounds - 1;

        return $this->teams % 2 === 1 && $this->teams - 1 >= $scoringRounds
            ? $scoringRounds * self::WEIGHT_OPPONENT
            : 0;
    }

    private function shuffle(): void
    {
        $slots = [];
        for ($round = 0; $round < $this->rounds; $round++) {
            $order = range(1, 2 * $this->perRound);
            shuffle($order);
            $slots[$round] = $order;
        }
        $this->load($slots);
    }

    /** @param  list<list<int>>  $slots */
    private function load(array $slots): void
    {
        $this->slots = $slots;
        $this->slotOf = array_map('array_flip', $slots);
    }

    /**
     * @return array{0: int, 1: list<list<int>>, 2: list<list<int>>} cost, slots, first table per match
     */
    private function phase1(int $goal, float $deadline): array
    {
        $cost = $this->totalCost();
        $best = $cost;
        $bestSlots = $this->slots;
        $bestTables = $this->baseTable;
        $temperature = 30.0;
        $cooling = (0.3 / 30.0) ** (1000 / self::PHASE_1_STEPS);

        for ($step = 1; $step <= self::PHASE_1_STEPS && $best > $goal; $step++) {
            if ($step % 1000 === 0) {
                $temperature *= $cooling;
                if (microtime(true) > $deadline) {
                    break;
                }
            }
            if ($this->pairsFlippable && $step % self::FLIP_EVERY === 0) {
                $round = mt_rand(1, $this->rounds - 1);
                $this->flipPairs($round);
                $flipped = $this->totalCost();
                if ($flipped > $cost && mt_rand() / 2147483647 >= exp(($cost - $flipped) / $temperature)) {
                    $this->flipPairs($round);

                    continue;
                }
                $cost = $flipped;
                if ($cost < $best) {
                    $best = $cost;
                    $bestSlots = $this->slots;
                    $bestTables = $this->baseTable;
                }

                continue;
            }
            [$round, $a, $b] = $this->randomSwap();
            $affected = $this->affectedTeams($round, $a, $b);
            $before = 0;
            foreach ($affected as $team) {
                $before += $this->teamCost($team);
            }
            $this->swap($round, $a, $b);
            $delta = -$before;
            foreach ($affected as $team) {
                $delta += $this->teamCost($team);
            }
            if ($delta > 0 && mt_rand() / 2147483647 >= exp(-$delta / $temperature)) {
                $this->swap($round, $a, $b);

                continue;
            }
            $cost += $delta;
            if ($cost < $best) {
                $best = $cost;
                $bestSlots = $this->slots;
                $bestTables = $this->baseTable;
            }
        }

        return [$best, $bestSlots, $bestTables];
    }

    private function totalCost(): int
    {
        $cost = 0;
        for ($team = 1; $team <= $this->teams; $team++) {
            $cost += $this->teamCost($team);
        }

        return $cost;
    }

    private function flipPairs(int $round): void
    {
        $this->baseTable[$round] = array_map(static fn ($table) => 2 - $table, $this->baseTable[$round]);
    }

    /**
     * Phase 1 cost may rise on the way but never in the result.
     *
     * @return list<list<int>>
     */
    private function phase2(int $phase1Best, float $deadline): array
    {
        $start = microtime(true);
        $duration = max(0.001, $deadline - $start);
        $cost = $phase1Best;
        $pauses = 0;
        for ($team = 1; $team <= $this->teams; $team++) {
            $pauses += $this->pauseCost($team);
        }
        $best = $pauses;
        $bestSlots = $this->slots;
        $hot = (float) max(1, $this->perRound);
        $temperature = $hot;
        // One lost table must cost clearly more than a typical gain in pauses.
        $weight = $this->perRound;

        for ($step = 1; $best > 0; $step++) {
            if ($step % 1000 === 0) {
                $progress = (microtime(true) - $start) / $duration;
                if ($progress >= 1) {
                    break;
                }
                $temperature = $hot * (0.02 ** $progress);
            }
            [$round, $a, $b] = $this->randomSwap();
            $affected = $this->affectedTeams($round, $a, $b);
            $costDelta = 0;
            foreach ($affected as $team) {
                $costDelta -= $this->teamCost($team);
            }
            $pauseDelta = -$this->pauseCost($a) - $this->pauseCost($b);
            $this->swap($round, $a, $b);
            foreach ($affected as $team) {
                $costDelta += $this->teamCost($team);
            }
            $pauseDelta += $this->pauseCost($a) + $this->pauseCost($b);

            $delta = $weight * $costDelta + $pauseDelta;
            if ($delta > 0 && mt_rand() / 2147483647 >= exp(-$delta / $temperature)) {
                $this->swap($round, $a, $b);

                continue;
            }
            $cost += $costDelta;
            $pauses += $pauseDelta;
            if ($cost <= $phase1Best && $pauses < $best) {
                $best = $pauses;
                $bestSlots = $this->slots;
            }
        }

        return $bestSlots;
    }

    /** @return array{0: int, 1: int, 2: int} round and two different teams */
    private function randomSwap(): array
    {
        $count = 2 * $this->perRound;
        $a = mt_rand(1, $count);
        $b = mt_rand(1, $count - 1);

        return [mt_rand(0, $this->rounds - 1), $a, $b >= $a ? $b + 1 : $b];
    }

    /** @return list<int> the two teams and their opponents, without the volunteer */
    private function affectedTeams(int $round, int $a, int $b): array
    {
        $opponentA = $this->slots[$round][$this->slotOf[$round][$a] ^ 1];
        $opponentB = $this->slots[$round][$this->slotOf[$round][$b] ^ 1];
        $teams = $opponentA === $b ? [$a, $b] : [$a, $b, $opponentA, $opponentB];

        return array_filter($teams, fn ($team) => $team <= $this->teams);
    }

    private function swap(int $round, int $a, int $b): void
    {
        $slotA = $this->slotOf[$round][$a];
        $slotB = $this->slotOf[$round][$b];
        $this->slots[$round][$slotA] = $b;
        $this->slots[$round][$slotB] = $a;
        $this->slotOf[$round][$a] = $slotB;
        $this->slotOf[$round][$b] = $slotA;
    }

    private function teamCost(int $team): int
    {
        $broken = 0;
        $volunteer = 0;
        $opponents = [];
        $tables = [];
        $testTable = null;
        $cost = 0;
        for ($round = 0; $round < $this->rounds; $round++) {
            $slot = $this->slotOf[$round][$team];
            $match = $slot >> 1;
            [$from, $to] = $this->window[$round][$team];
            if ($match < $from) {
                $broken += $from - $match;
            } elseif ($match > $to) {
                $broken += $match - $to;
            }
            $table = $this->baseTable[$round][$match] + ($slot & 1);
            $opponent = $this->slots[$round][$slot ^ 1];
            if ($opponent > $this->teams) {
                $volunteer++;
            } elseif ($round > 0) {
                $opponents[$opponent] = true;
            }
            if ($round === 0) {
                $testTable = $table;

                continue;
            }
            $tables[$table] = true;
            if ($round === 1 && $table !== $testTable) {
                $cost += self::WEIGHT_TEST_ROUND;
            }
        }
        if ($volunteer > $this->volunteerRange['max']) {
            $broken += $volunteer - $this->volunteerRange['max'];
        } elseif ($volunteer < $this->volunteerRange['min']) {
            $broken += $this->volunteerRange['min'] - $volunteer;
        }

        return $cost
            + self::WEIGHT_RULE * $broken
            + self::WEIGHT_OPPONENT * max(0, $this->targetOpponents - count($opponents))
            + self::WEIGHT_TABLE * max(0, $this->targetTables - count($tables));
    }

    /** Squared distance of every pause from the ideal "one full round minus one match". */
    private function pauseCost(int $team): int
    {
        if ($team > $this->teams) {
            return 0;
        }
        $cost = 0;
        for ($round = 1; $round < $this->rounds; $round++) {
            $shift = ($this->slotOf[$round][$team] >> 1) - ($this->slotOf[$round - 1][$team] >> 1);
            $cost += $shift * $shift;
        }

        return $cost;
    }

    /**
     * @param  list<list<int>>  $slots
     * @return list<array{round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int}>
     */
    private function toMatches(array $slots): array
    {
        $matches = [];
        foreach ($slots as $round => $teams) {
            for ($match = 0; $match < $this->perRound; $match++) {
                $table = $this->baseTable[$round][$match] + 1;
                $matches[] = [
                    'round' => $round,
                    'match_no' => $match + 1,
                    'table_1' => $table,
                    'table_2' => $table + 1,
                    'table_1_team' => $this->planTeam($teams[2 * $match]),
                    'table_2_team' => $this->planTeam($teams[2 * $match + 1]),
                ];
            }
        }

        return $matches;
    }

    private function planTeam(int $team): int
    {
        return $team > $this->teams ? 0 : $team;
    }
}
