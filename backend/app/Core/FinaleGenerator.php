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
        $day1Time->set($this->generateDay1ActivitiesWithTestRounds($day1Time));

        // Jury briefing day 1

        $day1Time->addMinutes($this->pp('f_ready_briefing_day_1'));

        $this->writer->withGroup('j_briefing_day_1', function () use ($day1Time) {
            $this->writer->insertActivity('j_briefing_day_1', $day1Time, $this->pp('f_duration_briefing_day_1'));
        });
        $day1Time->addMinutes($this->pp('f_duration_briefing_day_1'));

        // === PARTIES ===
        $this->generateDay1Parties();
    }

    /**
     * Day 1 jury activity per program: Challenge the Live Challenge, Future the "Future-Aktivität Tag 1".
     * Same codes and parameter suffixes, only the prefix differs; teams come in the order of the day-2 jury.
     */
    private const DAY_1 = [
        3 => ['prefix' => 'lc', 'jury' => 'j_with_team', 'transfer' => 'c_duration_transfer'],
        8 => ['prefix' => 'f8_d1', 'jury' => 'f8_j_with_team', 'transfer' => 'f8_duration_transfer'],
    ];

    /** Latest start of a test round after its earliest one, searched in steps of TEST_ROUND_STEP minutes. */
    private const TEST_ROUND_SEARCH = 240;

    private const TEST_ROUND_STEP = 5;

    /**
     * Both programs' day-1 activity, 3 lanes × 6 rounds, side by side from the same start. Test round 1 is game
     * round 1, test round 2 game round 2, both programs at the same time, each at the first moment no team is
     * at its activity (with transfer time). Returns the end of everything.
     */
    private function generateDay1ActivitiesWithTestRounds(TimeCursor $time): \DateTime
    {
        $start = clone $time->current();
        $tracks = [];
        foreach (self::DAY_1 as $program => $track) {
            $tracks[$program] = $track + $this->writeDay1Activity($start, $track);
        }

        $end = max(array_column($tracks, 'end'));
        $earliest = 0;
        foreach ([1, 2] as $testRound) {
            $offset = $this->firstFreeTestRoundStart($tracks, $testRound, $earliest);
            $roundEnd = 0;
            foreach ($tracks as $program => $track) {
                $roundEnd = max($roundEnd, $this->writeTestRound($start, $program, $testRound, $offset));
            }
            $end = max($end, $roundEnd);
            $earliest = $roundEnd + max(array_map(
                fn (int $program) => (int) $this->pp(self::writeConfig($program)->durationBreak),
                array_keys($tracks),
            ));

            if ($testRound === 2) {
                $this->generateRefereeDebriefAfterTR2(self::at($start, $roundEnd));
            }
        }

        Log::info('FinaleGenerator: day 1 activities and test rounds complete', ['plan_id' => $this->pp('g_plan')]);

        return self::at($start, $end);
    }

    /**
     * One program's day-1 activity: per round, with team then without, then a short break; a long break after
     * half the rounds; deliberations at the end.
     *
     * @param  array{prefix: string, jury: string, transfer: string}  $track
     * @return array{busy: array<int, list<array{0: int, 1: int}>>, end: int}  team => minutes with team, from $start
     */
    private function writeDay1Activity(\DateTime $start, array $track): array
    {
        $prefix = $track['prefix'];
        $withTeam = (int) $this->pp("{$prefix}_duration_with_team");
        $scoring = (int) $this->pp("{$prefix}_duration_scoring");
        $blocks = $this->day2JuryBlocks($track['jury']);

        $busy = [];
        $offset = 0;
        foreach ($blocks as $round => $lanes) {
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

        return ['busy' => $busy, 'end' => $offset + $minutes];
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
                foreach ($this->testRoundSlots($program, $testRound, $offset) as $slot) {
                    foreach ([$slot['match']->table_1_team, $slot['match']->table_2_team] as $team) {
                        foreach ($track['busy'][(int) $team] ?? [] as [$from, $to]) {
                            if ($slot['start'] < $to + $transfer && $from < $slot['end'] + $transfer) {
                                $free = false;
                                break 4;
                            }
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
     * Matches of game round $round, placed from $offset on the 4-table grid of RobotGameGenerator: a pair every
     * match duration, the second table pair next-start minutes later. A slot holds robot check (or alliance
     * meeting) and match.
     *
     * @return list<array{match: object, start: int, check: int, end: int}>
     */
    private function testRoundSlots(int $program, int $round, int $offset): array
    {
        $config = self::writeConfig($program);
        $duration = (int) $this->pp($config->durationTestMatch);
        $nextStart = (int) $this->pp($config->durationNextStart);
        $check = $config->checkCode !== null && $config->robotCheckParam !== null && $this->pp($config->robotCheckParam)
            ? (int) $this->pp($config->durationCheck)
            : 0;

        $matches = DB::table('match')
            ->where('plan', $this->pp('g_plan'))
            ->where('first_program', $program)
            ->where('round', $round)
            ->orderBy('match_no')
            ->get();

        $slots = [];
        foreach ($matches->values() as $index => $match) {
            $from = $offset + intdiv($index, 2) * $duration + ($index % 2) * $nextStart;
            $slots[] = ['match' => $match, 'start' => $from, 'check' => $check, 'end' => $from + $check + $duration];
        }

        return $slots;
    }

    /** Writes one program's test round; returns its end in minutes from $start. */
    private function writeTestRound(\DateTime $start, int $program, int $testRound, int $offset): int
    {
        $config = self::writeConfig($program);
        $slots = $this->testRoundSlots($program, $testRound, $offset);
        if ($slots === []) {
            return $offset;
        }

        $this->writer->insertActivityGroup($config->roundGroupCodes[0]);
        $activities = [];
        $end = $offset;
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
     * Generate referee debrief after TR2
     * Referees take a break and then meet to debrief
     */
    private function generateRefereeDebriefAfterTR2(\DateTime $tr2EndTime): void
    {
        // Create time cursor starting from end of TR2
        $refTime = new TimeCursor($tr2EndTime);
        
        // Add break before debrief
        $refTime->addMinutes($this->pp('r_duration_break'));
        
        // Referee debriefing
        $this->writer->withGroup('r_debriefing', function () use ($refTime) {
            $this->writer->insertActivity('r_debriefing', $refTime, $this->pp('r_duration_debriefing'));
        });
        
        Log::info("FinaleGenerator: Referee debrief after TR2 complete", [
            'plan_id' => $this->pp('g_plan'),
        ]);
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
     * Generate Day 1 briefings (working backwards from opening time)
     * Three briefings: Coaches, Robot Game Referees, Live Challenge Judges
     */
    private function generateDay1Briefings(\DateTime $openingStart): void
    {
        // Coach briefing (c_briefing)
        $this->writer->withGroup('c_briefing', function () use ($openingStart) {
            $cursor = new TimeCursor($openingStart);
            $cursor->subMinutes($this->pp('c_duration_briefing') + $this->pp('c_ready_opening_day_1'));
            $this->writer->insertActivity('c_briefing', $cursor, $this->pp('c_duration_briefing'));
        });

        // Robot Game referee briefing (r_briefing)
        $this->writer->withGroup('r_briefing', function () use ($openingStart) {
            $cursor = new TimeCursor($openingStart);
            $cursor->subMinutes($this->pp('r_duration_briefing') + $this->pp('c_ready_opening_day_1'));
            $this->writer->insertActivity('r_briefing', $cursor, $this->pp('r_duration_briefing'));
        });

        // Live Challenge judge briefing (lc_briefing)
        $this->writer->withGroup('lc_briefing', function () use ($openingStart) {
            $cursor = new TimeCursor($openingStart);
            $cursor->subMinutes($this->pp('lc_duration_briefing') + $this->pp('c_ready_opening_day_1'));
            $this->writer->insertActivity('lc_briefing', $cursor, $this->pp('lc_duration_briefing'));
        });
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
