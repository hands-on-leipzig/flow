<?php

namespace Tests\Unit;

use App\Services\VolunteerTeams;
use App\Support\VolunteerFit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VolunteerFitTest extends TestCase
{
    /** The empty place is round 2, minute 100 to 115; the jury needs 15 minutes, own matches 10. */
    #[DataProvider('cases')]
    public function test_rating(string $fit, int $missing, array $jury, array $matches): void
    {
        $this->assertSame(
            ['fit' => $fit, 'missing' => $missing],
            (new VolunteerFit(15, 10))->rate([100, 115], 2, $jury, $matches),
        );
    }

    public static function cases(): array
    {
        return [
            'exactly enough time' => ['ok', 0, [[40, 85], [130, 165]], [2 => [75, 90], 3 => [125, 140]]],
            'jury before too close' => ['tight', 5, [[40, 90]], [2 => [20, 35]]],
            'jury after too close' => ['tight', 5, [[125, 160]], [2 => [20, 35]]],
            'own match before too close' => ['tight', 5, [], [2 => [80, 95]]],
            'next own match too close' => ['tight', 10, [], [2 => [20, 35], 3 => [115, 130]]],
            'own match later' => ['later', 0, [], [1 => [20, 35], 2 => [140, 155]]],
            'own match later and too close' => ['later', 5, [], [2 => [120, 135]]],
            'at the jury' => ['none', 30, [[60, 115]], [2 => [20, 35]]],
            'in another match' => ['none', 15, [], [2 => [90, 105]]],
        ];
    }

    public function test_order_does_not_matter_in_the_test_round(): void
    {
        $this->assertSame('ok', (new VolunteerFit(15, 10))->rate([100, 115], 0, [], [0 => [125, 140]])['fit']);
    }

    public function test_other_times_give_another_result(): void
    {
        $this->assertSame('tight', (new VolunteerFit(20, 10))->rate([100, 115], 2, [[40, 85]], [2 => [20, 35]])['fit']);
        $this->assertSame('tight', (new VolunteerFit(15, 15))->rate([100, 115], 2, [], [2 => [75, 90]])['fit']);
    }

    public function test_every_round_gets_another_team_if_possible(): void
    {
        $ok = ['fit' => 'ok', 'missing' => 0];

        $this->assertSame([10 => 2, 11 => 1], $this->sorted(VolunteerTeams::spread([10 => [1 => $ok, 2 => $ok], 11 => [1 => $ok]])));
        // Better the same team twice than a worse one.
        $this->assertSame([10 => 1, 11 => 1], $this->sorted(VolunteerTeams::spread([
            10 => [1 => $ok, 2 => ['fit' => 'tight', 'missing' => 5]], 11 => [1 => $ok],
        ])));
        $this->assertSame([], VolunteerTeams::spread([10 => []]));
    }

    private function sorted(array $teams): array
    {
        ksort($teams);

        return $teams;
    }
}
