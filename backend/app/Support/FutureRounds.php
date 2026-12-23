<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Number of Future game rounds, and how judging runs alongside them.
 *
 * Game rounds count without the test round; the test round is game round 0.
 */
final class FutureRounds
{
    private const MIN_GAME_ROUNDS = 3;

    /** The planner's choice. Without one: one game round less than judging rounds, as before it could be chosen. */
    public static function gameRounds(int $teams, int $lanes, ?int $chosen = null): int
    {
        return $chosen ?: max(self::MIN_GAME_ROUNDS, self::judgingRounds($teams, $lanes) - 1);
    }

    public static function fromParams(PlanParameter $params): int
    {
        if ($params->get('g_finale', false)) {
            return Finale::GAME_ROUNDS;
        }

        return self::gameRounds(
            (int) $params->get('f8_teams', 0),
            (int) $params->get('f8_lanes', 0),
            (int) $params->get('f8_r_rounds', null),
        );
    }

    /** Every team is judged once, one team per lane and round. */
    public static function judgingRounds(int $teams, int $lanes): int
    {
        return (int) ceil($teams / max(1, $lanes));
    }

    /** Game round that lunch follows when Future has its own stage. */
    public static function lunchRound(int $gameRounds): int
    {
        return $gameRounds > self::MIN_GAME_ROUNDS ? 2 : 1;
    }

    /** Whether coupling() knows this pair. */
    public static function fit(int $judgingRounds, int $gameRounds): bool
    {
        return $judgingRounds - $gameRounds <= 1 && $judgingRounds - $gameRounds >= -3;
    }

    /**
     * Game round that each judging round runs alongside. The difference decides:
     * +1 all game rounds; 0 the last one is free of judging; -1 the test round as well;
     * -2 every other round from the test round on; -3 every other round from round 1 on.
     *
     * @return array<int, int> judging round (from 1) => game round
     */
    public static function coupling(int $judgingRounds, int $gameRounds): array
    {
        $gameRoundFor = match ($judgingRounds - $gameRounds) {
            1, 0 => static fn (int $judging) => $judging - 1,
            -1 => static fn (int $judging) => $judging,
            -2 => static fn (int $judging) => 2 * $judging - 2,
            -3 => static fn (int $judging) => 2 * $judging - 1,
            default => throw new InvalidArgumentException(
                "{$judgingRounds} Juryrunden passen nicht zu {$gameRounds} Spielrunden."
            ),
        };

        $coupling = [];
        for ($judging = 1; $judging <= $judgingRounds; $judging++) {
            $coupling[$judging] = $gameRoundFor($judging);
        }

        return $coupling;
    }
}
