<?php

namespace Tests\Feature;

use App\Services\BriefingsService;
use Tests\TestCase;

class BriefingsServiceTest extends TestCase
{
    public function test_boxes_of_an_opening(): void
    {
        $method = new \ReflectionMethod(BriefingsService::class, 'briefings');
        $service = (new \ReflectionClass(BriefingsService::class))->newInstanceWithoutConstructor();
        $names = fn (array $boxes) => array_column($boxes, 'duration');
        $programs = [['id' => 2], ['id' => 3], ['id' => 8]];

        $this->assertSame([
            'e1_duration_briefing_t', 'e1_duration_briefing_j',
            'c_duration_briefing', 'j_duration_briefing', 'r_duration_briefing',
            'f8_duration_briefing', 'f8_j_duration_briefing', 'f8_r_duration_briefing',
        ], $names($method->invoke($service, 'g_opening', $programs, false)));

        $this->assertSame(
            ['e2_duration_briefing_t', 'e2_duration_briefing_j'],
            $names($method->invoke($service, 'e2_opening', [['id' => 2]], false)),
        );

        // Finale day 2: no coaches, own referee durations.
        $this->assertSame(
            ['j_duration_briefing', 'r_duration_briefing_2', 'f8_j_duration_briefing', 'f8_r_duration_briefing_2'],
            $names($method->invoke($service, 'c+f8_opening', [['id' => 3], ['id' => 8]], true)),
        );
    }
}
