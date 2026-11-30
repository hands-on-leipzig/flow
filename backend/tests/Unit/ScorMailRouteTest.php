<?php

namespace Tests\Unit;

use App\Scor\ScorMailRoute;
use Tests\TestCase;

class ScorMailRouteTest extends TestCase
{
    public function test_dev_and_test_keep_the_mail_at_flow(): void
    {
        config(['app.url' => 'https://dev.flow.hands-on-technology.org']);
        $this->assertSame([ScorMailRoute::SINK], ScorMailRoute::recipients(['coach@example.org']));

        config(['app.url' => 'https://test.score.hands-on-technology.org']);
        $this->assertSame([ScorMailRoute::SINK], ScorMailRoute::recipients([]));
    }

    public function test_production_sends_to_the_coaches(): void
    {
        config(['app.url' => 'https://flow.hands-on-technology.org']);
        $this->assertSame(
            ['ada@example.org', 'bea@example.org'],
            ScorMailRoute::recipients(['ada@example.org', 'bea@example.org', 'ada@example.org']),
        );
        $this->assertSame([], ScorMailRoute::recipients([]));

        config(['app.url' => 'https://score.hands-on-technology.org']);
        $this->assertTrue(ScorMailRoute::production());
    }
}
