<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\VolunteerSearch;

/**
 * Searches a (nearly) optimal match plan (simulated annealing). No database access.
 *
 * Phase 1: hard rules, then opponents (Q3) and tables (Q2) in the order of the program.
 * Phase 2: spread of pauses (Q5) without giving up anything from phase 1. With an odd team count and known
 * times, first a team that can fill the empty place of each round without being scored (VolunteerSearch).
 *
 * Slots of a round: match index = slot >> 1, side = slot & 1.
 * The test round is never searched on its own: it plays the matches of round 1 in another order
 * ($testPosition), always on the same tables, so Q4 is met by construction.
 */
class MatchPlanOptimizer
{
    /** Phase 1 weight of a broken rule; must stay above the goals. */
    private const WEIGHT_RULE = 60;

    /** Steps per phase 1 run before it starts over from a new random plan. */
    private const PHASE_1_STEPS = 100_000;

    /** One in this many steps moves whole matches instead of teams. */
    private const MOVE_MATCH_EVERY = 4;

    /** One in this many phase 1 steps changes the table pair a round starts with. */
    private const FLIP_EVERY = 20;

    /** Share of the time limit that phase 1 may use at most. */
    private const PHASE_1_SHARE = 0.7;

    private int $teams;

    private int $rounds;

    private int $perRound;

    private int $targetOpponents;

    private int $targetTables;

    /** Weight per missing opponent and per missing table, see prepare(). */
    private int $weightOpponent;

    private int $weightTable;

    private bool $fourTables;

    private bool $needsMatchBetweenRounds;

    /** @var array<int, true> teams that must not play the last match of the test round */
    private array $notLastInTestRound;

    /** @var array<int, true> teams that must not play the first match of round 1 */
    private array $notFirstInRound1;

    /** @var array{min: int, max: int} */
    private array $volunteerRange;

    /** @var array{together: list<int>, apart: list<int>}|null  finale, round 2: see MatchPlanRules::finaleRound2Groups() */
    private ?array $finaleRound2;

    /** Only with an odd team count and known times. */
    private ?VolunteerSearch $volunteers = null;

    /** @var list<list<int>> first table of each match, per round */
    private array $baseTable;

    /** @var list<array<int, array{0: int, 1: int}>> allowed match indexes [from, to] per round and team */
    private array $window;

    /** @var list<int> match index in the test round per match index of round 1 */
    private array $testPosition;

    /** @var array<int, list<int>> team per slot, per scoring round; teams + 1 = volunteer */
    private array $slots;

    /** @var array<int, array<int, int>> slot per team, per scoring round */
    private array $slotOf;

    public function __construct(
        private readonly MatchPlanRules $rules,
        private readonly MatchPlanPairingQuality $pairingQuality,
    ) {}

    /** The optimizer for the one finale plan both programs share. */
    public function forFinale(): static
    {
        return new static($this->rules->forFinale(), $this->pairingQuality);
    }

    /**
     * @param  list<array<string, mixed>>  $stored  plan to start from if the search finds none as good in rules, Q2 and Q3;
     *                                              only used together with $volunteers
     * @return list<array{round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int}>
     */
    public function optimize(FirstProgram $program, int $teams, int $lanes, int $tables, float $seconds = 10.0, ?int $seed = null, ?int $gameRounds = null, ?VolunteerSearch $volunteers = null, array $stored = []): array
    {
        $this->volunteers = $volunteers;
        mt_srand($seed ?? random_int(0, PHP_INT_MAX >> 32));
        $this->prepare($program, $teams, $lanes, $tables, $gameRounds);

        $start = microtime(true);
        $goal = $this->bestPossiblePhase1();
        $bestCost = PHP_INT_MAX;
        $best = null;
        do {
            $this->shuffle();
            [$cost, $plan] = $this->phase1($goal, $start + $seconds * self::PHASE_1_SHARE);
            if ($cost < $bestCost) {
                $bestCost = $cost;
                $best = $plan;
            }
        } while ($bestCost > $goal && microtime(true) < $start + $seconds * self::PHASE_1_SHARE);

        $this->restore($best);
        $plan = $volunteers === null || $stored === [] ? null : $this->fromMatches($stored);
        if ($plan !== null) {
            $found = $this->missing();
            $this->restore($plan);
            $limits = $this->missing();
            if ($found[0] > $limits[0] || $found[1] > $limits[1] || $found[2] > $limits[2]) {
                $bestCost = $this->totalCost();
            } else {
                $this->restore($best);
            }
        }
        $this->restore($this->phase2($bestCost, $start + $seconds));

        return $this->toMatches();
    }

    /**
     * Quality of a plan in the order that counts; smaller is better at the first difference:
     * broken rules, then teams that miss opponents (Q3) and tables (Q2) for Future 8+, tables and opponents
     * for Challenge, then the test round (Q4), the empty places without a fitting team if times are known,
     * and the spread of pauses (Q5).
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: float}
     */
    public function rank(FirstProgram $program, array $matches, int $teams, int $lanes, int $tables, ?int $gameRounds = null, ?VolunteerSearch $volunteers = null): array
    {
        $pairing = $this->pairingQuality->evaluate($matches, $teams, $tables);
        $missing = [$teams - $pairing['q3_ok_count'], $teams - $pairing['q2_ok_count']];
        if ($program === FirstProgram::CHALLENGE) {
            $missing = array_reverse($missing);
        }

        return [
            count($this->rules->violations($program, $matches, $teams, $lanes, $tables, $gameRounds)),
            ...$missing,
            $teams - $pairing['q4_ok_count'],
            $volunteers?->rate($matches) ?? 0,
            round($this->pairingQuality->pauses($matches, $teams)['stddev'], 2),
        ];
    }

    /**
     * Whether a plan should replace the stored one. A better place for volunteers may only cost pauses:
     * with $volunteers none of rules, Q3, Q2 and Q4 may get worse on its own.
     *
     * @param  list<array<string, mixed>>  $matches
     * @param  list<array<string, mixed>>  $stored
     */
    public function isBetter(FirstProgram $program, array $matches, array $stored, int $teams, int $lanes, int $tables, ?int $gameRounds = null, ?VolunteerSearch $volunteers = null): bool
    {
        $new = $this->rank($program, $matches, $teams, $lanes, $tables, $gameRounds, $volunteers);
        $old = $this->rank($program, $stored, $teams, $lanes, $tables, $gameRounds, $volunteers);
        if ($volunteers !== null) {
            for ($goal = 0; $goal < 4; $goal++) {
                if ($new[$goal] > $old[$goal]) {
                    return false;
                }
            }
        }

        return $new < $old;
    }

    private function prepare(FirstProgram $program, int $teams, int $lanes, int $tables, ?int $gameRounds): void
    {
        $this->teams = $teams;
        $this->fourTables = $tables === 4;
        $this->rounds = $this->rules->rounds($program, $teams, $lanes, $gameRounds);
        $this->perRound = $this->rules->matchesPerRound($teams);
        $this->targetOpponents = min($this->rounds - 1, $teams - 1);
        $this->targetTables = min($tables, $this->rounds - 1);
        $this->volunteerRange = $this->rules->volunteerRange($program, $teams, $lanes, $gameRounds);
        $this->needsMatchBetweenRounds = $this->rules->needsMatchBetweenRounds($program, $teams);
        $this->notLastInTestRound = array_fill_keys($this->rules->notLastInTestRound($program, $teams, $lanes), true);
        $this->notFirstInRound1 = array_fill_keys($this->rules->notFirstInRound1($program, $teams, $lanes), true);
        $this->finaleRound2 = $this->rules->finaleRound2Groups($teams, $lanes);
        // Where tables come first, one table outweighs the four opponents that two repeated matches cost;
        // where opponents come first, one opponent outweighs two tables.
        [$this->weightOpponent, $this->weightTable] = $program === FirstProgram::CHALLENGE ? [7, 30] : [14, 6];

        $windows = $this->rules->juryWindows($program, $teams, $lanes, $gameRounds)['rounds'];
        $this->baseTable = [];
        $this->window = [];
        for ($round = 0; $round < $this->rounds; $round++) {
            // 4 tables: pairs alternate. With an odd number of matches one pair is used once more,
            // so scoring rounds take turns; the search may change that.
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
            ? $scoringRounds * $this->weightOpponent
            : 0;
    }

    private function shuffle(): void
    {
        $slots = [];
        for ($round = 1; $round < $this->rounds; $round++) {
            $order = range(1, 2 * $this->perRound);
            shuffle($order);
            $slots[$round] = $order;
        }
        $this->baseTable[0] = $this->baseTable[1];
        $this->restore([$slots, range(0, $this->perRound - 1), $this->baseTable]);
    }

    /** @return array{0: array<int, list<int>>, 1: list<int>, 2: list<list<int>>} */
    private function snapshot(): array
    {
        return [$this->slots, $this->testPosition, $this->baseTable];
    }

    /** @param  array{0: array<int, list<int>>, 1: list<int>, 2: list<list<int>>}  $plan */
    private function restore(array $plan): void
    {
        [$this->slots, $this->testPosition, $this->baseTable] = $plan;
        $this->slotOf = array_map('array_flip', $this->slots);
    }

    /**
     * @return array{0: int, 1: array{0: array<int, list<int>>, 1: list<int>, 2: list<list<int>>}} cost, plan
     */
    private function phase1(int $goal, float $deadline): array
    {
        $cost = $this->totalCost();
        $best = $cost;
        $bestPlan = $this->snapshot();
        $temperature = 30.0;
        $cooling = (0.3 / 30.0) ** (1000 / self::PHASE_1_STEPS);

        for ($step = 1; $step <= self::PHASE_1_STEPS && $best > $goal; $step++) {
            if ($step % 1000 === 0) {
                $temperature *= $cooling;
                if (microtime(true) > $deadline) {
                    break;
                }
            }
            if ($this->fourTables && $step % self::FLIP_EVERY === 0) {
                $before = $this->snapshot();
                $this->flipPairs(mt_rand(0, $this->rounds - 1));
                $delta = $this->totalCost() - $cost;
                if ($delta > 0 && mt_rand() / 2147483647 >= exp(-$delta / $temperature)) {
                    $this->restore($before);

                    continue;
                }
            } else {
                $move = $this->randomMove();
                $affected = $this->affectedTeams($move);
                $delta = -$this->groupCost($move);
                foreach ($affected as $team) {
                    $delta -= $this->teamCost($team);
                }
                $this->apply($move);
                $delta += $this->groupCost($move);
                foreach ($affected as $team) {
                    $delta += $this->teamCost($team);
                }
                if ($delta > 0 && mt_rand() / 2147483647 >= exp(-$delta / $temperature)) {
                    $this->apply($move);

                    continue;
                }
            }
            $cost += $delta;
            if ($cost < $best) {
                $best = $cost;
                $bestPlan = $this->snapshot();
            }
        }

        return [$best, $bestPlan];
    }

    private function totalCost(): int
    {
        $cost = 0;
        for ($team = 1; $team <= $this->teams; $team++) {
            $cost += $this->teamCost($team);
        }

        return $cost + $this->groupCost();
    }

    /**
     * Let a round start with the other table pair. The test round follows round 1; on its own (round 0)
     * it can only change if both pairs are used equally often: neighbouring matches then trade places.
     */
    private function flipPairs(int $round): void
    {
        $flip = static fn ($table) => 2 - $table;
        if ($round === 0) {
            if ($this->perRound % 2 === 1) {
                return;
            }
            $this->testPosition = array_map(static fn ($position) => $position ^ 1, $this->testPosition);
            $this->baseTable[0] = array_map($flip, $this->baseTable[0]);

            return;
        }
        $this->baseTable[$round] = array_map($flip, $this->baseTable[$round]);
        if ($round === 1) {
            $this->baseTable[0] = array_map($flip, $this->baseTable[0]);
        }
    }

    /**
     * Phase 1 cost may rise on the way but never in the result.
     *
     * @return array{0: array<int, list<int>>, 1: list<int>, 2: list<list<int>>}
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
        $places = $this->placeCosts();
        $limits = $places === [] ? [] : $this->missing();
        $best = $pauses;
        $bestOpen = $open = array_sum($places);
        $bestPlan = $this->snapshot();
        // Hot enough to leave the plan of phase 1 again; a lost goal still costs more than typical pauses.
        $hot = 25.0 * $this->perRound;
        $temperature = $hot;
        $weight = $this->perRound / 2;

        // Measured with all odd combinations: more weight finds fewer fitting teams and worse pauses.
        $openWeight = $this->perRound / 8;

        for ($step = 1; $best > 0 || $bestOpen > 0; $step++) {
            if ($step % 1000 === 0) {
                $progress = (microtime(true) - $start) / $duration;
                if ($progress >= 1) {
                    break;
                }
                $temperature = $hot * ((2.0 / $hot) ** $progress);
            }
            $move = $this->randomMove();
            $affected = $this->affectedTeams($move);
            $costDelta = -$this->groupCost($move);
            $pauseDelta = 0;
            foreach ($affected as $team) {
                $costDelta -= $this->teamCost($team);
                $pauseDelta -= $this->pauseCost($team);
            }
            $this->apply($move);
            $costDelta += $this->groupCost($move);
            foreach ($affected as $team) {
                $costDelta += $this->teamCost($team);
                $pauseDelta += $this->pauseCost($team);
            }

            $newPlaces = $places === [] ? [] : $this->placeCosts($places, $move[1]);
            $openDelta = array_sum($newPlaces) - $open;

            $delta = $weight * $costDelta + $pauseDelta + $openWeight * $openDelta;
            if ($delta > 0 && mt_rand() / 2147483647 >= exp(-$delta / $temperature)) {
                $this->apply($move);

                continue;
            }
            $cost += $costDelta;
            $pauses += $pauseDelta;
            $open += $openDelta;
            $places = $newPlaces;
            if ($cost <= $phase1Best && ($open < $bestOpen || ($open === $bestOpen && $pauses < $best)) && $this->keeps($limits)) {
                $best = $pauses;
                $bestOpen = $open;
                $bestPlan = $this->snapshot();
            }
        }

        return $bestPlan;
    }

    /**
     * A move swaps two teams of a scoring round, or two whole matches of a round (0 = test round).
     * Applying it twice changes nothing.
     *
     * @return array{0: bool, 1: int, 2: int, 3: int} whole matches?, round, two teams or two match indexes
     */
    private function randomMove(): array
    {
        $matches = mt_rand(1, self::MOVE_MATCH_EVERY) === 1 && $this->perRound > 1;
        $count = $matches ? $this->perRound : 2 * $this->perRound;
        $a = mt_rand(1, $count);
        $b = mt_rand(1, $count - 1);
        $b = $b >= $a ? $b + 1 : $b;
        if (! $matches) {
            return [false, mt_rand(1, $this->rounds - 1), $a, $b];
        }
        $a--;
        $b--;
        // Half of these moves order the test round, the only way to change it apart from round 1.
        // Its matches may only trade places on the same tables.
        $sameTables = $this->baseTable[1][$a] === $this->baseTable[1][$b];

        return [true, $sameTables && mt_rand(0, 1) === 0 ? 0 : mt_rand(1, $this->rounds - 1), $a, $b];
    }

    /**
     * Teams whose costs change, without the volunteer.
     *
     * @param  array{0: bool, 1: int, 2: int, 3: int}  $move
     * @return list<int>
     */
    private function affectedTeams(array $move): array
    {
        [$matches, $round, $a, $b] = $move;
        $slots = $this->slots[max(1, $round)];
        if (! $matches) {
            $a = $this->slotOf[$round][$a] >> 1;
            $b = $this->slotOf[$round][$b] >> 1;
        }
        $teams = $a === $b
            ? [$slots[2 * $a], $slots[2 * $a + 1]]
            : [$slots[2 * $a], $slots[2 * $a + 1], $slots[2 * $b], $slots[2 * $b + 1]];

        return array_filter($teams, fn ($team) => $team <= $this->teams);
    }

    /** @param  array{0: bool, 1: int, 2: int, 3: int}  $move */
    private function apply(array $move): void
    {
        [$matches, $round, $a, $b] = $move;
        if (! $matches) {
            $this->swap($round, $a, $b);
        } elseif ($round === 0) {
            [$this->testPosition[$a], $this->testPosition[$b]] = [$this->testPosition[$b], $this->testPosition[$a]];
        } else {
            $this->swap($round, $this->slots[$round][2 * $a], $this->slots[$round][2 * $b]);
            $this->swap($round, $this->slots[$round][2 * $a + 1], $this->slots[$round][2 * $b + 1]);
        }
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

    /**
     * Rules for a group of teams, not one team: finale round 2, see MatchPlanRules::finaleRound2Groups().
     * Only moves in round 2 can change it.
     *
     * @param  array{0: bool, 1: int, 2: int, 3: int}|null  $move
     */
    private function groupCost(?array $move = null): int
    {
        if ($this->finaleRound2 === null || ($move !== null && $move[1] !== 2)) {
            return 0;
        }
        $broken = 0;
        $matches = [];
        foreach ($this->finaleRound2['together'] as $team) {
            $slot = $this->slotOf[2][$team];
            $matches[$slot >> 1] = $this->baseTable[2][$slot >> 1];
            if (in_array($this->slots[2][$slot ^ 1], $this->finaleRound2['apart'], true)) {
                $broken++;
            }
        }
        $broken += max(0, count($matches) - (int) ceil(count($this->finaleRound2['together']) / 2));
        // Its matches take turns on the table pairs.
        $broken += max(0, max([0, ...array_count_values($matches)]) - (int) ceil(count($matches) / 2));

        return self::WEIGHT_RULE * $broken;
    }

    private function teamCost(int $team): int
    {
        $broken = 0;
        $volunteer = 0;
        $opponents = [];
        $tables = [];
        $lastMatch = $this->perRound - 1;
        // Test round: same match and tables as round 1, only its position counts.
        $before = $this->testPosition[$this->slotOf[1][$team] >> 1];
        [$from, $to] = $this->window[0][$team];
        $broken += max(0, $from - $before, $before - $to);
        if ($before === $lastMatch && isset($this->notLastInTestRound[$team])) {
            $broken++;
        }
        if ($this->slotOf[1][$team] >> 1 === 0 && isset($this->notFirstInRound1[$team])) {
            $broken++;
        }
        for ($round = 1; $round < $this->rounds; $round++) {
            $slot = $this->slotOf[$round][$team];
            $match = $slot >> 1;
            [$from, $to] = $this->window[$round][$team];
            if ($match < $from) {
                $broken += $from - $match;
            } elseif ($match > $to) {
                $broken += $match - $to;
            }
            if ($match === 0 && $before === $lastMatch && $this->needsMatchBetweenRounds) {
                $broken++;
            }
            $before = $match;
            $opponent = $this->slots[$round][$slot ^ 1];
            if ($opponent > $this->teams) {
                $volunteer++;
            } else {
                $opponents[$opponent] = true;
            }
            $tables[$this->baseTable[$round][$match] + ($slot & 1)] = true;
        }
        if ($volunteer > $this->volunteerRange['max']) {
            $broken += $volunteer - $this->volunteerRange['max'];
        } elseif ($volunteer < $this->volunteerRange['min']) {
            $broken += $this->volunteerRange['min'] - $volunteer;
        }

        return self::WEIGHT_RULE * $broken
            + $this->weightOpponent * max(0, $this->targetOpponents - count($opponents))
            + $this->weightTable * max(0, $this->targetTables - count($tables));
    }

    /**
     * Cost of the empty place per round, [] without volunteers. After a move only the rounds it can change.
     *
     * @param  array<int, int>  $before
     * @return array<int, int>
     */
    private function placeCosts(array $before = [], ?int $movedRound = null): array
    {
        if ($this->volunteers === null) {
            return [];
        }
        $rounds = match ($movedRound) {
            null => range(0, $this->rounds - 1),
            // The test round plays the matches of round 1.
            1 => array_unique([...$this->volunteers->touchedBy(0), ...$this->volunteers->touchedBy(1)]),
            default => $this->volunteers->touchedBy($movedRound),
        };
        $costs = $before;
        foreach ($rounds as $round) {
            $costs[$round] = $this->volunteers->cost($round, $this->slotOf, $this->testPosition);
        }

        return $costs;
    }

    /** @return array{0: int, 1: int, 2: int} broken rules, teams that miss opponents, teams that miss tables */
    private function missing(): array
    {
        $missing = [0, 0, 0];
        for ($team = 1; $team <= $this->teams; $team++) {
            $opponents = [];
            $tables = [];
            for ($round = 1; $round < $this->rounds; $round++) {
                $slot = $this->slotOf[$round][$team];
                $opponent = $this->slots[$round][$slot ^ 1];
                if ($opponent <= $this->teams) {
                    $opponents[$opponent] = true;
                }
                $tables[$this->baseTable[$round][$slot >> 1] + ($slot & 1)] = true;
            }
            $missing[1] += count($opponents) < $this->targetOpponents ? 1 : 0;
            $missing[2] += count($tables) < $this->targetTables ? 1 : 0;
            $missing[0] += intdiv($this->teamCost($team), self::WEIGHT_RULE);
        }

        return $missing;
    }

    /** @param  array{0: int, 1: int, 2: int}|array{}  $limits */
    private function keeps(array $limits): bool
    {
        if ($limits === []) {
            return true;
        }
        $missing = $this->missing();

        return $missing[0] <= $limits[0] && $missing[1] <= $limits[1] && $missing[2] <= $limits[2];
    }

    /**
     * A stored plan as a starting point; null if the test round does not play the matches of round 1.
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array{0: array<int, list<int>>, 1: list<int>, 2: list<list<int>>}|null
     */
    private function fromMatches(array $matches): ?array
    {
        $slots = [];
        $baseTable = $this->baseTable;
        $testRound = [];
        foreach ($matches as $match) {
            [$round, $position] = [(int) $match['round'], (int) $match['match_no'] - 1];
            $teams = array_map(fn ($team) => (int) $team ?: $this->teams + 1, [$match['table_1_team'], $match['table_2_team']]);
            $baseTable[$round][$position] = (int) $match['table_1'] - 1;
            if ($round === 0) {
                $testRound[implode('-', $teams).'-'.$match['table_1']] = $position;
            } else {
                $slots[$round][2 * $position] = $teams[0];
                $slots[$round][2 * $position + 1] = $teams[1];
            }
        }
        if (count($slots) !== $this->rounds - 1) {
            return null;
        }
        $testPosition = [];
        for ($match = 0; $match < $this->perRound; $match++) {
            $key = ($slots[1][2 * $match] ?? 0).'-'.($slots[1][2 * $match + 1] ?? 0).'-'.($baseTable[1][$match] + 1);
            if (! isset($testRound[$key])) {
                return null;
            }
            $testPosition[$match] = $testRound[$key];
        }
        foreach ($slots as $round => $teams) {
            ksort($teams);
            if (count(array_unique($teams)) !== 2 * $this->perRound) {
                return null;
            }
            $slots[$round] = array_values($teams);
        }
        ksort($slots);

        return [$slots, $testPosition, $baseTable];
    }

    /** Squared distance of every pause from the ideal "one full round minus one match". */
    private function pauseCost(int $team): int
    {
        if ($team > $this->teams) {
            return 0;
        }
        $cost = 0;
        $before = $this->testPosition[$this->slotOf[1][$team] >> 1];
        for ($round = 1; $round < $this->rounds; $round++) {
            $match = $this->slotOf[$round][$team] >> 1;
            $cost += ($match - $before) ** 2;
            $before = $match;
        }

        return $cost;
    }

    /**
     * @return list<array{round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int}>
     */
    private function toMatches(): array
    {
        $matches = [];
        $matchAt = array_flip($this->testPosition);
        for ($round = 0; $round < $this->rounds; $round++) {
            for ($position = 0; $position < $this->perRound; $position++) {
                $match = $round === 0 ? $matchAt[$position] : $position;
                $teams = $this->slots[max(1, $round)];
                $table = $this->baseTable[$round][$position] + 1;
                $matches[] = [
                    'round' => $round,
                    'match_no' => $position + 1,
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
