<?php

namespace App\Support;

/**
 * How well teams can fill the empty places of a match plan while it is being searched. Rules: VolunteerFit.
 *
 * Built once from the timetables of real plans of one combination (with and without robot check, ...), then only
 * bit masks are combined. Per timetable a team at a place has three marks: does not fit, not even with little
 * time, not at all. A place is as good as its best team, separately for each mark.
 */
final class VolunteerSearch
{
    /** Cost per timetable: no team fits / not even with little time / no team at all. */
    private const COSTS = [20, 4, 2];

    /** @var array<int, array<int, array<int, int>>> marks by round, position and team, from the jury */
    private array $jury = [];

    /** @var array<int, array<int, array<int, list<int>>>> marks by round and position, then own round and position */
    private array $own = [];

    /** @var array<int, list<int>> rounds whose place can change when a round changes */
    private array $touchedBy = [];

    private int $timetables;

    /**
     * @param  list<array{fit: VolunteerFit, jury: array<int, list<array{0: int, 1: int}>>, times: array<int, array<int, array{0: int, 1: int}>>}>  $timetables
     */
    public function __construct(private readonly int $teams, private readonly int $rounds, private readonly int $perRound, array $timetables)
    {
        $this->timetables = count($timetables);
        foreach ($timetables as $index => ['fit' => $fit, 'jury' => $jury, 'times' => $times]) {
            for ($round = 0; $round < $rounds; $round++) {
                for ($position = 0; $position < $perRound; $position++) {
                    $place = $times[$round][$position + 1];
                    for ($team = 1; $team <= $teams; $team++) {
                        $this->jury[$round][$position][$team] = ($this->jury[$round][$position][$team] ?? 0)
                            | $this->marks($index, $fit->rate($place, 0, $jury[$team] ?? [], []));
                    }
                    for ($ownRound = 0; $ownRound < $rounds; $ownRound++) {
                        for ($own = 0; $own < $perRound; $own++) {
                            // Only the match of the same round has to be over; round 0 leaves the order out.
                            $rating = $fit->rate($place, $ownRound === $round ? $round : 0, [], [$ownRound => $times[$ownRound][$own + 1]]);
                            $this->own[$round][$position][$ownRound][$own] = ($this->own[$round][$position][$ownRound][$own] ?? 0)
                                | $this->marks($index, $rating);
                        }
                    }
                }
            }
        }

        for ($ownRound = 0; $ownRound < $rounds; $ownRound++) {
            $this->touchedBy[$ownRound] = [];
            for ($round = 0; $round < $rounds; $round++) {
                if ($round === $ownRound || max(array_map(static fn ($own) => max($own[$ownRound]), $this->own[$round])) > 0) {
                    $this->touchedBy[$ownRound][] = $round;
                }
            }
        }
        // Rounds far away never matter.
        foreach ($this->own as $round => $positions) {
            foreach ($positions as $position => $own) {
                $this->own[$round][$position] = array_filter($own, static fn ($marks) => max($marks) > 0);
            }
        }
    }

    /** @return list<int> */
    public function touchedBy(int $round): array
    {
        return $this->touchedBy[$round];
    }

    /**
     * Cost of the empty place of a round, 0 = a team fits in every timetable.
     *
     * @param  array<int, array<int, int>>  $slotOf  slot by scoring round and team; teams + 1 is the empty place
     * @param  list<int>  $testPosition  position in the test round by position in round 1
     */
    public function cost(int $round, array $slotOf, array $testPosition): int
    {
        $position = $slotOf[max(1, $round)][$this->teams + 1] >> 1;
        if ($round === 0) {
            $position = $testPosition[$position];
        }
        $jury = $this->jury[$round][$position];
        $own = $this->own[$round][$position];
        $open = (1 << (3 * $this->timetables)) - 1;
        for ($team = 1; $team <= $this->teams; $team++) {
            $marks = $jury[$team];
            foreach ($own as $ownRound => $byPosition) {
                $marks |= $byPosition[$ownRound === 0 ? $testPosition[$slotOf[1][$team] >> 1] : $slotOf[$ownRound][$team] >> 1];
            }
            $open &= $marks;
            if ($open === 0) {
                return 0;
            }
        }

        return $this->weigh($open);
    }

    /**
     * Cost of all empty places of a plan.
     *
     * @param  list<array<string, mixed>>  $matches
     */
    public function rate(array $matches): int
    {
        $positions = [];
        foreach ($matches as $match) {
            foreach (['table_1_team', 'table_2_team'] as $column) {
                $positions[(int) $match['round']][(int) $match[$column] ?: $this->teams + 1] = (int) $match['match_no'] - 1;
            }
        }

        $cost = 0;
        for ($round = 0; $round < $this->rounds; $round++) {
            $position = $positions[$round][$this->teams + 1];
            $open = (1 << (3 * $this->timetables)) - 1;
            for ($team = 1; $team <= $this->teams; $team++) {
                $marks = $this->jury[$round][$position][$team];
                foreach ($this->own[$round][$position] as $ownRound => $byPosition) {
                    $marks |= $byPosition[$positions[$ownRound][$team]];
                }
                $open &= $marks;
            }
            $cost += $this->weigh($open);
        }

        return $cost;
    }

    /** @param  array{fit: string, missing: int}  $rating */
    private function marks(int $timetable, array $rating): int
    {
        $marks = match ($rating['fit']) {
            VolunteerFit::OK => 0,
            VolunteerFit::TIGHT => 0b001,
            VolunteerFit::LATER => 0b011,
            VolunteerFit::NONE => 0b111,
        };

        return $marks << (3 * $timetable);
    }

    private function weigh(int $open): int
    {
        $cost = 0;
        for ($index = 0; $open > 0; $index++, $open >>= 1) {
            $cost += ($open & 1) * self::COSTS[$index % 3];
        }

        return $cost;
    }
}
