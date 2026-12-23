<?php

namespace Tests\Unit;

use App\Support\Finale;
use PHPUnit\Framework\TestCase;

class FinaleTest extends TestCase
{
    public function test_the_finale_runs_on_two_days_every_other_event_on_one(): void
    {
        $this->assertSame(2, Finale::daysForLevel(3));
        $this->assertSame(2, Finale::daysForLevel('3'), 'DRAHT sends the level as text');
        $this->assertSame(1, Finale::daysForLevel(1));
        $this->assertSame(1, Finale::daysForLevel(2));
        $this->assertSame(1, Finale::daysForLevel(null));
    }

    public function test_two_judging_rounds_run_alongside_one_game_round(): void
    {
        $this->assertSame([1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 6 => 3], Finale::coupling());
        $this->assertSame([true, false, true, false, true, false], array_map(Finale::judgedBeforeGameRound(...), range(1, 6)));
        $this->assertNull(Finale::gameRoundForJudgingBlock(7));
    }
}
