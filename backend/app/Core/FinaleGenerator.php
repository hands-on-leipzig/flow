<?php

namespace App\Core;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Enums\FirstProgram;
use App\Support\PlanParameter;
use App\Support\UsesPlanParameter;

class FinaleGenerator
{
    use UsesPlanParameter;

    private ActivityWriter $writer;

    public function __construct(ActivityWriter $writer, PlanParameter $params)
    {
        $this->writer = $writer;
        $this->params = $params; // Defined in UsesPlanParameter trait

        Log::info('FinaleGenerator constructed', [
            'plan_id' => $params->get('g_plan'),
            'c_teams' => $params->get('c_teams'),
        ]);
    }

    /**
     * Main generation method for finale events
     * Handles complete 2-day generation: Day 1 (Live Challenge + Test Rounds) and Day 2 (Main Competition)
     * 
     * Note: Day 2 is generated first to create judging and robot game match plans.
     * Day 1 then copies the team-to-lane assignments from Day 2.
     */
    public function generate(): void
    {
        Log::info("FinaleGenerator: Start generation", [
            'plan_id' => $this->pp('g_plan'),
            'e_mode' => $this->exploreMode(),
        ]);

        // Store original date (Day 1)
        $originalDate = $this->pp('g_date');
        
        // Advance date by one day for Day 2 generation
        $day2Date = (clone $originalDate)->modify('+1 day');
        $this->params->add('g_date', $day2Date->format('Y-m-d'), 'date');
        
        Log::info("FinaleGenerator: Generating Day 2", ['date' => $day2Date->format('Y-m-d')]);
        
        // Generate Day 2 FIRST: Creates judging lanes and robot game match plan
        // This establishes the team-to-lane assignments that Day 1 will reuse
        $this->generateDay2();

        // Restore original date for Day 1 generation
        $this->params->add('g_date', $originalDate->format('Y-m-d'), 'date');
        
        Log::info("FinaleGenerator: Generating Day 1", ['date' => $originalDate->format('Y-m-d')]);

        // Generate Day 1: Live Challenge + Test Rounds
        // Uses the same team-to-lane assignments as Day 2
        $this->generateDay1();

        Log::info("FinaleGenerator: Generation complete", [
            'plan_id' => $this->pp('g_plan'),
        ]);
    }

    /**
     * Generate Day 1 activities (Live Challenge Day)
     * Timeline: Briefings → Opening → Live Challenge and Future activity with TR1/TR2 → Jury briefing → Parties
     * 
     * IMPORTANT: Called AFTER generateDay2() to reuse team-to-lane assignments
     */
    private function generateDay1(): void
    {
        Log::info("FinaleGenerator: Generating Day 1", [
            'plan_id' => $this->pp('g_plan'),
        ]);

        // Initialize time cursor for Day 1
        // Start at opening ceremony time, then work backwards for briefings
        $day1Time = new TimeCursor($this->pp('g_date'));
        $day1Time->setTime($this->pp('f_start_opening_day_1'));

        // Store opening start time for later use
        $openingStart = clone $day1Time->current();

        // === BRIEFINGS (before opening, working backwards) ===
        $this->generateDay1Briefings($openingStart);

        // === OPENING CEREMONY ===
        // Reset time to opening start
        $day1Time = new TimeCursor($openingStart);
        
        $this->writer->withGroup('c_opening_day_1', function () use ($day1Time) {
            $this->writer->insertActivity('c_opening_day_1', $day1Time, $this->pp('f_duration_opening_day_1'));
        });
        $day1Time->addMinutes($this->pp('f_duration_opening_day_1'));

        // === TRANSITION TO ACTIVITIES ===
        $day1Time->addMinutes($this->pp('f_ready_action_day_1'));

        // === LIVE CHALLENGE, FUTURE ACTIVITY DAY 1 AND TEST ROUNDS ===
        $ends = $this->generateDay1ActivitiesWithTestRounds($day1Time);

        // === JURY BRIEFING FOR DAY 2, each program after its own day 1 ===
        foreach (self::DAY_1 as $program => $track) {
            [$code, $ready, $duration] = $track['jury_briefing'];
            $cursor = new TimeCursor($ends[$program]);
            $cursor->addMinutes($this->pp($ready));
            $this->writer->withGroup($code, function () use ($code, $cursor, $duration) {
                $this->writer->insertActivity($code, $cursor, $this->pp($duration));
            });
        }

        // === PARTIES ===
        $this->generateDay1Parties();
    }

    /**
     * Day 1 jury activity per program: Challenge the Live Challenge, Future the "Future-Aktivität Tag 1".
     * Same codes and parameter suffixes, only the prefix differs; teams come in the order of the day-2 jury.
     */
    private const DAY_1 = [
        3 => ['prefix' => 'lc', 'jury' => 'j_with_team', 'transfer' => 'c_duration_transfer',
            'debriefing' => ['r_debriefing', 'r_duration_break', 'r_duration_debriefing'],
            'jury_briefing' => ['j_briefing_day_1', 'f_ready_briefing_day_1', 'f_duration_briefing_day_1']],
        8 => ['prefix' => 'f8_d1', 'jury' => 'f8_j_with_team', 'transfer' => 'f8_duration_transfer',
            'debriefing' => ['f8_r_debriefing', 'f8_r_duration_break', 'f8_r_duration_debriefing'],
            'jury_briefing' => ['f8_j_briefing_day_1', 'f8_j_ready_briefing_day_1', 'f8_j_duration_briefing_day_1']],
    ];

    /** Day-1 briefings before the opening: code => duration parameter. */
    private const DAY_1_BRIEFINGS = [
        'c_briefing' => 'c_duration_briefing',
        'r_briefing' => 'r_duration_briefing',
        'lc_briefing' => 'lc_duration_briefing',
        'f8_briefing' => 'f8_duration_briefing',
        'f8_r_briefing' => 'f8_r_duration_briefing',
        'f8_d1_briefing' => 'f8_d1_duration_briefing',
    ];

    /** Test round 2 starts with this judging round of the day-1 activity. */
    private const TEST_ROUND_2_WITH_ROUND = 4;

    /** Most slots test round 2 may take per pair of tables with the matches of game round 2. */
    private const TEST_ROUND_2_MAX_TURNS = 8;

    /** Most slots a rearranged test round may take. */
    private const TEST_ROUND_MAX_SLOTS = 64;

    /** Latest start of a test round after its earliest one, searched in steps of TEST_ROUND_STEP minutes. */
    private const TEST_ROUND_SEARCH = 240;

    private const TEST_ROUND_STEP = 5;

    /**
     * Both programs' day-1 activity, 3 lanes × 6 rounds, side by side from the same start. Test round 1 is game
     * round 1, both programs at the first moment no team is at its activity (with transfer time). Test round 2
     * starts with judging round 4 of the activity and plays the matches of game round 2, same pairings and
     * tables, in an order that keeps every team away from its activity. After test round 2 the referees debrief.
     *
     * @return array<int, \DateTime>  program => end of its day 1
     */
    private function generateDay1ActivitiesWithTestRounds(TimeCursor $time): array
    {
        $start = clone $time->current();
        $tracks = [];
        foreach (self::DAY_1 as $program => $track) {
            $tracks[$program] = $track + $this->writeDay1Activity($start, $track);
        }

        $offset = $this->firstFreeTestRoundStart($tracks, 1, 0);
        $ends = [];
        foreach ($tracks as $program => $track) {
            $end = $this->writeTestRound($start, $program, $this->testRoundSlots($program, $this->roundMatches($program, 1), $offset));
            $ends[$program] = max($track['end'], $end);
        }

        foreach ($tracks as $program => $track) {
            $slots = $this->testRound2Slots($program, $track, $track['round_starts'][self::TEST_ROUND_2_WITH_ROUND] ?? 0);
            $end = $this->writeTestRound($start, $program, $slots);
            $ends[$program] = max($ends[$program], $end);

            [$code, $break, $duration] = $track['debriefing'];
            $cursor = new TimeCursor(self::at($start, $end + (int) $this->pp($break)));
            $this->writer->withGroup($code, function () use ($code, $cursor, $duration) {
                $this->writer->insertActivity($code, $cursor, $this->pp($duration));
            });
            $ends[$program] = max($ends[$program], $end + (int) $this->pp($break) + (int) $this->pp($duration));
        }

        Log::info('FinaleGenerator: day 1 activities and test rounds complete', ['plan_id' => $this->pp('g_plan')]);

        return array_map(fn (int $minutes) => self::at($start, $minutes), $ends);
    }

    /**
     * One program's day-1 activity: per round, with team then without, then a short break; a long break after
     * half the rounds; deliberations at the end.
     *
     * @param  array{prefix: string, jury: string, transfer: string}  $track
     * @return array{busy: array<int, list<array{0: int, 1: int}>>, round_starts: array<int, int>, end: int}  minutes from $start
     */
    private function writeDay1Activity(\DateTime $start, array $track): array
    {
        $prefix = $track['prefix'];
        $withTeam = (int) $this->pp("{$prefix}_duration_with_team");
        $scoring = (int) $this->pp("{$prefix}_duration_scoring");
        $blocks = $this->day2JuryBlocks($track['jury']);

        $busy = [];
        $roundStarts = [];
        $offset = 0;
        foreach ($blocks as $round => $lanes) {
            $roundStarts[$round] = $offset;
            $this->writer->withGroup("{$prefix}_package", function () use ($start, $lanes, $offset, $withTeam, $scoring, $prefix) {
                $activities = [];
                foreach ($lanes as $lane => $team) {
                    foreach ([["{$prefix}_with_team", $offset, $withTeam], ["{$prefix}_scoring", $offset + $withTeam, $scoring]] as [$code, $from, $minutes]) {
                        $activities[] = [
                            'activityTypeCode' => $code,
                            'start' => self::at($start, $from)->format('Y-m-d H:i:s'),
                            'end' => self::at($start, $from + $minutes)->format('Y-m-d H:i:s'),
                            'juryLane' => $lane,
                            'juryTeam' => $team,
                        ];
                    }
                }
                $this->writer->insertActivitiesBulk($activities);
            });
            foreach ($lanes as $team) {
                $busy[$team][] = [$offset, $offset + $withTeam];
            }
            $offset += $withTeam + $scoring;
            if ($round < count($blocks)) {
                $offset += (int) $this->pp($round === intdiv(count($blocks), 2) ? "{$prefix}_duration_break_long" : "{$prefix}_duration_break_short");
            }
        }

        $offset += (int) $this->pp("{$prefix}_ready_deliberations");
        $minutes = (int) $this->pp("{$prefix}_duration_deliberations");
        $this->writer->withGroup("{$prefix}_deliberations", function () use ($prefix, $start, $offset, $minutes) {
            $this->writer->insertActivity("{$prefix}_deliberations", new TimeCursor(self::at($start, $offset)), $minutes);
        });

        return ['busy' => $busy, 'round_starts' => $roundStarts, 'end' => $offset + $minutes];
    }

    /**
     * Teams per day-2 judging round and lane, as day 2 wrote them.
     *
     * @return array<int, array<int, int>>  judging round (from 1) => lane => team
     */
    private function day2JuryBlocks(string $juryCode): array
    {
        $rows = DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $this->pp('g_plan'))
            ->where('d.code', $juryCode)
            ->orderBy('a.start')
            ->orderBy('a.jury_lane')
            ->get(['a.start', 'a.jury_lane', 'a.jury_team']);

        $blocks = [];
        foreach ($rows->groupBy('start')->values() as $index => $block) {
            foreach ($block as $row) {
                $blocks[$index + 1][(int) $row->jury_lane] = (int) $row->jury_team;
            }
        }

        return $blocks;
    }

    /**
     * First start, from $earliest on, at which test round $testRound of every program keeps each team away from
     * its day-1 activity by at least the transfer time. Without one: $earliest, with a warning.
     *
     * @param  array<int, array{busy: array<int, list<array{0: int, 1: int}>>, transfer: string}>  $tracks
     */
    private function firstFreeTestRoundStart(array $tracks, int $testRound, int $earliest): int
    {
        for ($offset = $earliest; $offset <= $earliest + self::TEST_ROUND_SEARCH; $offset += self::TEST_ROUND_STEP) {
            $free = true;
            foreach ($tracks as $program => $track) {
                $transfer = (int) $this->pp($track['transfer']);
                foreach ($this->testRoundSlots($program, $this->roundMatches($program, $testRound), $offset) as $slot) {
                    foreach ([$slot['match']->table_1_team, $slot['match']->table_2_team] as $team) {
                        if (! self::keepsAway($track['busy'][(int) $team] ?? [], $slot['start'], $slot['end'], $transfer)) {
                            $free = false;
                            break 3;
                        }
                    }
                }
            }
            if ($free) {
                return $offset;
            }
        }

        Log::warning('FinaleGenerator: no test round start keeps the transfer time', [
            'plan_id' => $this->pp('g_plan'),
            'test_round' => $testRound,
        ]);

        return $earliest;
    }

    /**
     * Matches placed from $offset on the 4-table grid of RobotGameGenerator: a pair every match duration, the
     * second table pair next-start minutes later. A slot holds robot check (or alliance meeting) and match.
     *
     * @param  iterable<object>  $matches  in slot order; null for an empty slot
     * @return list<array{match: object, start: int, check: int, end: int}>
     */
    private function testRoundSlots(int $program, iterable $matches, int $offset): array
    {
        [$duration, $nextStart, $check] = $this->testRoundGrid($program);

        $slots = [];
        $index = 0;
        foreach ($matches as $match) {
            $from = $offset + intdiv($index, 2) * $duration + ($index % 2) * $nextStart;
            if ($match !== null) {
                $slots[] = ['match' => $match, 'start' => $from, 'check' => $check, 'end' => $from + $check + $duration];
            }
            $index++;
        }

        return $slots;
    }

    /** @return array{0: int, 1: int, 2: int}  match duration, next start, robot check or alliance meeting */
    private function testRoundGrid(int $program): array
    {
        $config = self::writeConfig($program);
        $check = $config->checkCode !== null && $config->robotCheckParam !== null && $this->pp($config->robotCheckParam)
            ? (int) $this->pp($config->durationCheck)
            : 0;

        return [(int) $this->pp($config->durationTestMatch), (int) $this->pp($config->durationNextStart), $check];
    }

    private function roundMatches(int $program, int $round)
    {
        return DB::table('match')
            ->where('plan', $this->pp('g_plan'))
            ->where('first_program', $program)
            ->where('round', $round)
            ->orderBy('match_no')
            ->get();
    }

    /**
     * Test round 2 from $offset: the matches of game round 2 with their pairings and tables, only in another
     * order. The two pairs of tables take turns on the grid; whichever starts, the earliest end wins. If no order
     * keeps every team away from its day-1 activity, the teams are paired anew.
     *
     * @param  array{busy: array<int, list<array{0: int, 1: int}>>, transfer: string}  $track
     * @return list<array{match: object, start: int, check: int, end: int}>
     */
    private function testRound2Slots(int $program, array $track, int $offset): array
    {
        $byTables = [[], []];
        foreach ($this->roundMatches($program, 2) as $match) {
            $byTables[(int) $match->table_1 <= 2 ? 0 : 1][] = $match;
        }

        $best = null;
        foreach ([0, 1] as $first) {
            $slots = [];
            foreach ($byTables as $tables => $matches) {
                $order = $this->earliestOrder($program, $track, $offset, $matches, $tables === $first ? 0 : 1);
                if ($order === null) {
                    continue 2;
                }
                $slots += $order;
            }
            if ($slots !== [] && ($best === null || max(array_keys($slots)) < max(array_keys($best)))) {
                $best = $slots;
            }
        }

        if ($best === null) {
            Log::warning('FinaleGenerator: test round 2 cannot keep the matches of game round 2', ['plan_id' => $this->pp('g_plan'), 'first_program' => $program]);

            return $this->rearrangedTestRoundSlots($program, $track, $offset);
        }

        return $this->testRoundSlots($program, array_map(fn (int $slot) => $best[$slot] ?? null, range(0, max(array_keys($best)))), $offset);
    }

    /**
     * The matches of one pair of tables on every second slot from $parity, ending as early as possible.
     *
     * @param  list<object>  $matches
     * @return array<int, object>|null  slot => match; null if no order works
     */
    private function earliestOrder(int $program, array $track, int $offset, array $matches, int $parity): ?array
    {
        $place = function (array $left, int $turn, int $turns) use (&$place, $program, $track, $offset, $parity): ?array {
            if ($left === []) {
                return [];
            }
            if (count($left) > $turns - $turn) {
                return null;
            }
            $slot = 2 * $turn + $parity;
            foreach ($left as $index => $match) {
                if (! $this->fitsTestRoundSlot($program, $track, $offset, (int) $match->table_1_team, $slot)
                    || ! $this->fitsTestRoundSlot($program, $track, $offset, (int) $match->table_2_team, $slot)) {
                    continue;
                }
                $rest = $place(array_diff_key($left, [$index => true]), $turn + 1, $turns);
                if ($rest !== null) {
                    return [$slot => $match] + $rest;
                }
            }

            return $place($left, $turn + 1, $turns); // slot stays empty
        };

        for ($turns = count($matches); $turns <= self::TEST_ROUND_2_MAX_TURNS; $turns++) {
            $order = $place($matches, 0, $turns);
            if ($order !== null) {
                return $order;
            }
        }

        return null;
    }

    /** Is the team away from its day-1 activity, with transfer time, for the whole slot? */
    private function fitsTestRoundSlot(int $program, array $track, int $offset, int $team, int $slot): bool
    {
        [$duration, $nextStart, $check] = $this->testRoundGrid($program);
        $from = $offset + intdiv($slot, 2) * $duration + ($slot % 2) * $nextStart;

        return self::keepsAway($track['busy'][$team] ?? [], $from, $from + $check + $duration, (int) $this->pp($track['transfer']));
    }

    /**
     * Fallback for test round 2 from $offset: the teams of game round 2, slot by slot on the grid. Each slot takes up to two
     * teams that keep away from their day-1 activity, those whose free stretch ends soonest first, ties in the
     * order of game round 2. Even slots play on tables 1+2, odd ones on 3+4; a slot nobody fits stays empty.
     *
     * @param  array{busy: array<int, list<array{0: int, 1: int}>>, transfer: string}  $track
     * @return list<array{match: object, start: int, check: int, end: int}>
     */
    private function rearrangedTestRoundSlots(int $program, array $track, int $offset): array
    {
        $left = [];
        foreach ($this->roundMatches($program, 2) as $match) {
            foreach ([$match->table_1_team, $match->table_2_team] as $team) {
                if ((int) $team > 0) {
                    $left[] = (int) $team;
                }
            }
        }

        $fits = fn (int $team, int $slot): bool => $this->fitsTestRoundSlot($program, $track, $offset, $team, $slot);

        $matches = [];
        for ($slot = 0; $left !== [] && $slot < self::TEST_ROUND_MAX_SLOTS; $slot++) {
            $candidates = [];
            foreach ($left as $position => $team) {
                if (! $fits($team, $slot)) {
                    continue;
                }
                $stretch = 1;
                while ($slot + $stretch < self::TEST_ROUND_MAX_SLOTS && $fits($team, $slot + $stretch)) {
                    $stretch++;
                }
                $candidates[] = [$stretch, $position, $team];
            }
            sort($candidates);
            $picked = array_column(array_slice($candidates, 0, 2), 2);
            $left = array_values(array_diff($left, $picked));

            $tables = $slot % 2 === 0 ? [1, 2] : [3, 4];
            $matches[] = $picked === [] ? null : (object) [
                'table_1' => $tables[0], 'table_1_team' => $picked[0],
                'table_2' => $tables[1], 'table_2_team' => $picked[1] ?? 0,
            ];
        }

        if ($left !== []) {
            Log::warning('FinaleGenerator: test round 2 could not place every team', ['plan_id' => $this->pp('g_plan'), 'teams' => $left]);
        }

        return $this->testRoundSlots($program, $matches, $offset);
    }

    /** @param  list<array{0: int, 1: int}>  $busy */
    private static function keepsAway(array $busy, int $from, int $to, int $transfer): bool
    {
        foreach ($busy as [$busyFrom, $busyTo]) {
            if ($from < $busyTo + $transfer && $busyFrom < $to + $transfer) {
                return false;
            }
        }

        return true;
    }

    /**
     * Writes one program's test round; returns its end in minutes from $start.
     *
     * @param  list<array{match: object, start: int, check: int, end: int}>  $slots
     */
    private function writeTestRound(\DateTime $start, int $program, array $slots): int
    {
        $config = self::writeConfig($program);
        if ($slots === []) {
            return 0;
        }

        $this->writer->insertActivityGroup($config->roundGroupCodes[0]);
        $activities = [];
        $end = 0;
        foreach ($slots as $slot) {
            $match = $slot['match'];
            $teams = [$match->table_1, $match->table_1_team, $match->table_2, $match->table_2_team];
            if ($slot['check'] > 0) {
                $activities[] = $this->prepareActivity($config->checkCode, new TimeCursor(self::at($start, $slot['start'])), $slot['check'], null, null, ...$teams);
            }
            $activities[] = $this->prepareActivity($config->matchCode, new TimeCursor(self::at($start, $slot['start'] + $slot['check'])), $slot['end'] - $slot['start'] - $slot['check'], null, null, ...$teams);
            $end = max($end, $slot['end']);
        }
        $this->writer->insertActivitiesBulk($activities);

        return $end;
    }

    private static function writeConfig(int $program): RobotGameWriteConfig
    {
        return $program === FirstProgram::FUTURE_8->value ? RobotGameWriteConfig::future8() : RobotGameWriteConfig::challenge();
    }

    private static function at(\DateTime $start, int $minutes): \DateTime
    {
        return (clone $start)->modify("+{$minutes} minutes");
    }

    /**
     * Prepare activity data for bulk insert
     * Mirrors RobotGameGenerator::prepareActivity()
     */
    private function prepareActivity(
        string $activityTypeCode,
        TimeCursor $time,
        int $duration,
        ?int $juryLane, ?int $juryTeam,
        ?int $table1, ?int $table1Team,
        ?int $table2, ?int $table2Team
    ): array {
        $start = $time->current()->format('Y-m-d H:i:s');
        $endCursor = $time->copy();
        $endCursor->addMinutes($duration);
        $end = $endCursor->current()->format('Y-m-d H:i:s');

        return [
            'activityTypeCode' => $activityTypeCode,
            'start' => $start,
            'end' => $end,
            'juryLane' => $juryLane,
            'juryTeam' => $juryTeam,
            'table1' => $table1,
            'table1Team' => $table1Team,
            'table2' => $table2,
            'table2Team' => $table2Team,
        ];
    }

    /**
     * Generate parties for Day 1
     * Team party and volunteer party at fixed times
     */
    private function generateDay1Parties(): void
    {
        Log::info("FinaleGenerator: Generating Day 1 parties", [
            'plan_id' => $this->pp('g_plan'),
        ]);

        // Team Party
        $teamPartyTime = new TimeCursor($this->pp('g_date'));
        $teamPartyTime->setTime($this->pp('g_start_party_teams'));
        
        $this->writer->withGroup('g_party_teams', function () use ($teamPartyTime) {
            $this->writer->insertActivity('g_party_teams', $teamPartyTime, $this->pp('g_duration_party_teams'));
        });

        // Volunteer Party
        $volunteerPartyTime = new TimeCursor($this->pp('g_date'));
        $volunteerPartyTime->setTime($this->pp('g_start_party_volunteers'));
        
        $this->writer->withGroup('g_party_volunteers', function () use ($volunteerPartyTime) {
            $this->writer->insertActivity('g_party_volunteers', $volunteerPartyTime, $this->pp('g_duration_party_volunteers'));
        });

        Log::info("FinaleGenerator: Day 1 parties complete", [
            'plan_id' => $this->pp('g_plan'),
        ]);
    }

    /**
     * Day-1 briefings: coaches, referees and the day-1 activity jury of both programs, each ending
     * c_ready_opening_day_1 minutes before the opening.
     */
    private function generateDay1Briefings(\DateTime $openingStart): void
    {
        foreach (self::DAY_1_BRIEFINGS as $code => $duration) {
            $this->writer->withGroup($code, function () use ($code, $duration, $openingStart) {
                $cursor = new TimeCursor($openingStart);
                $cursor->subMinutes($this->pp($duration) + $this->pp('c_ready_opening_day_1'));
                $this->writer->insertActivity($code, $cursor, $this->pp($duration));
            });
        }
    }

    /**
     * Generate Day 2 activities
     * - Opening ceremony
     * - 5 rounds of judging (5 lanes, same team assignment as Day 1)
     * - 3 Robot Game rounds (R1, R2, R3 - no test rounds on Day 2)
     * - Robot Game Finals (16→8→4→2)
     * - Awards ceremony
     * - Explore activities (if enabled) based on e_mode
     */
    /**
     * Generate Day 2 activities (Main Competition Day)
     * Simply delegates to PlanGeneratorCore's one-day event generation with our modified params
     * All finale-specific logic (briefings, RG mapping, finals) is already in the existing generators
     */
    private function generateDay2(): void
    {
        Log::info("FinaleGenerator: Generating Day 2", [
            'plan_id' => $this->pp('g_plan'),
            'e_mode' => $this->exploreMode(),
        ]);

        // Day 2 is a standard one-day event - reuse the existing logic with our params
        $core = new PlanGeneratorCore($this->pp('g_plan'), $this->params);
        $core->generateOneDayEvent();
    }

}
