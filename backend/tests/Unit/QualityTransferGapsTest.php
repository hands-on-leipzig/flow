<?php

namespace Tests\Unit;

use App\Services\QualityEvaluatorService;
use ReflectionMethod;
use Tests\TestCase;

class QualityTransferGapsTest extends TestCase
{
    public function test_gaps_are_minutes_between_activities(): void
    {
        $this->assertSame([1 => 15, 2 => 5], $this->gaps([
            ['2026-05-01 09:00:00', '2026-05-01 09:30:00'],
            ['2026-05-01 09:45:00', '2026-05-01 10:00:00'],
            ['2026-05-01 10:05:00', '2026-05-01 10:20:00'],
        ]));
    }

    public function test_the_night_between_finale_days_is_no_transfer(): void
    {
        $this->assertSame([1 => 10, 2 => 20], $this->gaps([
            ['2026-05-01 16:00:00', '2026-05-01 16:30:00'],
            ['2026-05-01 16:40:00', '2026-05-01 17:00:00'],
            ['2026-05-02 09:00:00', '2026-05-02 09:30:00'],
            ['2026-05-02 09:50:00', '2026-05-02 10:00:00'],
        ]));
    }

    private function gaps(array $times): array
    {
        $activities = array_map(fn (array $t) => (object) ['start' => $t[0], 'end' => $t[1]], $times);

        return (new ReflectionMethod(QualityEvaluatorService::class, 'transferGaps'))
            ->invoke(new QualityEvaluatorService, $activities);
    }
}
