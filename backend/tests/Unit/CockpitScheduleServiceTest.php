<?php

namespace Tests\Unit;

use App\Services\ActivityFetcherService;
use App\Services\CockpitScheduleService;
use App\Support\EventDayClock;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class CockpitScheduleServiceTest extends TestCase
{
    private const DAY = '2027-01-30';

    private const PROGRAMS = [
        2 => ['name' => 'EXPLORE', 'logo_stem' => 'fll_explore', 'sequence' => 13],
        3 => ['name' => 'CHALLENGE', 'logo_stem' => 'fll_challenge', 'sequence' => 14],
        8 => ['name' => 'FUTURE_8', 'logo_stem' => 'fll_future8', 'sequence' => 2],
    ];

    public function test_group_stays_running_during_its_own_pause_and_is_not_upcoming(): void
    {
        $rows = [
            $this->row(1, 3, '10:00', '10:20', 'Vorrunde 1'),
            $this->row(1, 3, '10:40', '11:00', 'Vorrunde 1'),
            $this->row(2, 3, '11:30', '12:00', 'Vorrunde 2'),
        ];

        $state = $this->state($rows, '10:30');

        $this->assertSame(['Vorrunde 1'], array_column($state['now'], 'name'));
        $this->assertSame('10:00', $state['now'][0]['start']);
        $this->assertSame('11:00', $state['now'][0]['end']);
        $this->assertSame(['Vorrunde 2'], array_column($state['next'], 'name'));
    }

    public function test_next_has_the_first_start_per_program_with_all_ties_and_the_joint_one(): void
    {
        $rows = [
            $this->row(1, 3, '11:00', '11:30', 'C Briefing'),
            $this->row(2, 3, '11:00', '11:45', 'C Jury'),
            $this->row(3, 3, '12:00', '12:30', 'C später'),
            $this->row(4, 2, '14:00', '15:00', 'E spät'),
            $this->row(5, 0, '13:00', '14:00', 'Mittag'),
            $this->row(6, null, '15:00', '15:30', 'Gemeinsam später'),
        ];

        $state = $this->state($rows, '10:00');

        $this->assertSame([], $state['now']);
        $this->assertSame(['Mittag', 'E spät', 'C Briefing', 'C Jury'], array_column($state['next'], 'name'));
        $this->assertNull($state['next'][0]['program_id']);
    }

    public function test_order_is_joint_first_then_program_sequence(): void
    {
        $rows = [
            $this->row(1, 3, '09:00', '12:00', 'C'),
            $this->row(2, 2, '08:00', '12:00', 'E'),
            $this->row(3, 8, '10:00', '12:00', 'F8'),
            $this->row(4, null, '10:30', '12:00', 'Alle'),
        ];

        $this->assertSame(['Alle', 'F8', 'E', 'C'], array_column($this->state($rows, '11:00')['now'], 'name'));
    }

    public function test_programs_that_are_not_in_the_event_do_not_appear(): void
    {
        $rows = [
            $this->row(1, 8, '10:00', '12:00', 'F8 läuft'),
            $this->row(2, 8, '13:00', '14:00', 'F8 später'),
            $this->row(3, 3, '10:00', '12:00', 'C läuft'),
        ];
        $programs = self::PROGRAMS;
        unset($programs[8]);

        $state = $this->state($rows, '11:00', $programs);

        $this->assertSame(['C läuft'], array_column($state['now'], 'name'));
        $this->assertSame([], $state['next']);
    }

    public function test_edges_start_counts_as_running_and_end_does_not(): void
    {
        $rows = [
            $this->row(1, 3, '10:00', '11:00', 'Erste'),
            $this->row(2, 3, '11:00', '12:00', 'Zweite'),
            $this->row(3, null, '12:00', '12:00', 'Ende ca.'),
        ];

        $this->assertSame(['Zweite'], array_column($this->state($rows, '11:00')['now'], 'name'));
        $this->assertSame(['Ende ca.'], array_column($this->state($rows, '12:00')['now'], 'name'));
        $this->assertSame([], $this->state($rows, '12:01')['now']);
    }

    public function test_other_days_are_ignored(): void
    {
        $rows = [
            $this->row(1, 3, '10:00', '12:00', 'Tag 1'),
            $this->row(2, 3, '10:00', '12:00', 'Tag 2', null, '2027-01-31'),
        ];

        $state = $this->state($rows, '09:00');

        $this->assertSame(['Tag 1'], array_column($state['next'], 'name'));
    }

    public function test_rooms_are_unique_and_in_room_order(): void
    {
        $rows = [
            $this->row(1, 3, '10:00', '10:30', 'Jury', ['202', 2]),
            $this->row(1, 3, '10:00', '10:30', 'Jury', ['201', 1]),
            $this->row(1, 3, '10:30', '11:00', 'Jury', ['202', 2]),
            $this->row(1, 3, '10:30', '11:00', 'Jury'),
        ];

        $this->assertSame(['201', '202'], $this->state($rows, '10:15')['now'][0]['rooms']);
    }

    public function test_test_clock_is_off_from_the_first_to_the_last_day_in_berlin_time(): void
    {
        $allowed = [
            '2027-01-29 22:59:59' => true,
            '2027-01-29 23:00:00' => false, // 00:00 in Berlin on day 1
            '2027-01-30 12:00:00' => false,
            '2027-01-31 12:00:00' => false,
            '2027-02-01 22:59:59' => false, // 23:59:59 in Berlin on day 3
            '2027-02-01 23:00:00' => true,
        ];
        try {
            foreach ($allowed as $now => $expected) {
                Carbon::setTestNow($now);
                $this->assertSame($expected, EventDayClock::testAllowed(self::DAY, 3), $now);
            }
            $this->assertFalse(EventDayClock::testAllowed(null));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_test_clock_picks_time_and_day_within_the_event(): void
    {
        $this->assertSame('2027-01-31 09:05', EventDayClock::at(self::DAY, 2, '09:05', 2)?->format('Y-m-d H:i'));
        $this->assertSame('2027-01-30 09:05', EventDayClock::at(self::DAY, 1, '09:05', 5)?->format('Y-m-d H:i'));
        $this->assertNull(EventDayClock::at(self::DAY, 1, '25:00'));
        $this->assertNull(EventDayClock::at(null, 1, '09:05'));
    }

    private function state(array $rows, string $time, array $programs = self::PROGRAMS): array
    {
        return (new CockpitScheduleService(new ActivityFetcherService))->nowAndNext(
            collect($rows),
            $programs,
            Carbon::parse(self::DAY.' '.$time, EventDayClock::TZ),
        );
    }

    private function row(int $group, ?int $program, string $start, string $end, string $name, ?array $room = null, string $day = self::DAY): object
    {
        return (object) [
            'activity_group_id' => $group,
            'group_first_program_id' => $program,
            'group_atd_name' => $name,
            'start_time' => "$day $start:00",
            'end_time' => "$day $end:00",
            'room_name' => $room[0] ?? null,
            'room_sequence' => $room[1] ?? null,
        ];
    }
}
