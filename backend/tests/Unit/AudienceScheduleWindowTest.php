<?php

namespace Tests\Unit;

use App\Services\ActivityFetcherService;
use App\Services\AudienceSchedule;
use Carbon\Carbon;
use Tests\TestCase;

class AudienceScheduleWindowTest extends TestCase
{
    public function test_window_keeps_full_rest_now_and_next(): void
    {
        $schedule = new AudienceSchedule(new ActivityFetcherService);
        $pivot = Carbon::parse('2026-06-01 10:00', 'Europe/Berlin');
        $rows = collect([
            (object) ['start_time' => '2026-06-01 09:00', 'end_time' => '2026-06-01 09:30'],
            (object) ['start_time' => '2026-06-01 09:30', 'end_time' => '2026-06-01 10:30'],
            (object) ['start_time' => '2026-06-01 10:15', 'end_time' => '2026-06-01 10:45'],
            (object) ['start_time' => '2026-06-01 11:00', 'end_time' => '2026-06-01 11:30'],
        ]);

        $this->assertCount(4, $schedule->window($rows, 'full', $pivot, 30));
        $this->assertCount(3, $schedule->window($rows, 'rest', $pivot, 30));
        $this->assertSame(
            ['2026-06-01 09:30'],
            $schedule->window($rows, 'now', $pivot, 30)->pluck('start_time')->all(),
        );
        $this->assertSame(
            ['2026-06-01 10:15'],
            $schedule->window($rows, 'next', $pivot, 30)->pluck('start_time')->all(),
        );
        $this->assertSame(
            ['2026-06-01 09:30', '2026-06-01 10:15'],
            $schedule->window($rows, 'upcoming', $pivot, 30)->pluck('start_time')->all(),
        );
    }

    public function test_following_finds_the_next_start_however_far_away(): void
    {
        $schedule = new AudienceSchedule(new ActivityFetcherService);
        $rows = collect([
            (object) ['id' => 1, 'start_time' => '2026-06-02 09:00', 'end_time' => '2026-06-02 09:30'],
            (object) ['id' => 2, 'start_time' => '2026-06-01 09:30', 'end_time' => '2026-06-01 10:30'],
            (object) ['id' => 3, 'start_time' => '2026-06-01 14:00', 'end_time' => '2026-06-01 14:30'],
            (object) ['id' => 4, 'start_time' => '2026-06-01 14:00', 'end_time' => '2026-06-01 15:00'],
        ]);
        $ids = fn (string $time) => $schedule->following($rows, Carbon::parse($time, 'Europe/Berlin'))->pluck('id')->all();

        $this->assertSame([3, 4], $ids('2026-06-01 10:00'));
        $this->assertSame([3, 4], $ids('2026-06-01 14:00'));
        $this->assertSame([1], $ids('2026-06-01 14:01'));
        $this->assertSame([], $ids('2026-06-02 09:01'));
    }
}
