<?php

namespace Tests\Unit;

use App\Print\RoomOverviewTcpdfRenderer;
use PHPUnit\Framework\TestCase;

class RoomOverviewTcpdfRendererTest extends TestCase
{
    public function test_renders_rooms_and_entries_with_a_day_band_for_several_days(): void
    {
        $pdf = (new RoomOverviewTcpdfRenderer)->render([
            'title_long' => 'Finale Test',
            'days' => [
                '2027-04-09' => [['room' => 'PK 11.1', 'rows' => [['time' => '09:00–09:35', 'program' => 'Challenge', 'activity' => 'Jury 1']]]],
                '2027-04-10' => [['room' => 'Aula', 'rows' => [['time' => 'ganzer Tag', 'program' => 'Explore', 'activity' => 'Teamraum: Alpha']]]],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }
}
