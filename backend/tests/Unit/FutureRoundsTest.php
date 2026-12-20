<?php

namespace Tests\Unit;

use App\Support\FutureRounds;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FutureRoundsTest extends TestCase
{
    public function test_without_a_choice_one_game_round_less_than_judging_rounds_but_at_least_three(): void
    {
        $this->assertSame(3, FutureRounds::gameRounds(3, 1));
        $this->assertSame(3, FutureRounds::gameRounds(8, 2));
        $this->assertSame(4, FutureRounds::gameRounds(9, 2));
        $this->assertSame(5, FutureRounds::gameRounds(11, 2));
        $this->assertSame(5, FutureRounds::gameRounds(8, 2, 5));
        $this->assertSame(3, FutureRounds::gameRounds(8, 2, 0));
    }

    public function test_difference_decides_which_game_rounds_have_judging(): void
    {
        $expected = [
            [4, 3, [0, 1, 2, 3]], [6, 5, [0, 1, 2, 3, 4, 5]],
            [3, 3, [0, 1, 2]], [5, 5, [0, 1, 2, 3, 4]],
            [3, 4, [1, 2, 3]], [4, 5, [1, 2, 3, 4]],
            [3, 5, [0, 2, 4]], [4, 6, [0, 2, 4, 6]],
            [3, 6, [1, 3, 5]],
        ];
        foreach ($expected as [$judging, $games, $rounds]) {
            $this->assertSame(array_combine(range(1, $judging), $rounds), FutureRounds::coupling($judging, $games), "{$judging} / {$games}");
        }
    }

    public function test_more_judging_than_game_rounds_including_the_test_round_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FutureRounds::coupling(5, 3);
    }
}
