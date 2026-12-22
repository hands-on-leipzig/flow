<?php

namespace App\Support;

use App\Enums\FirstProgram;

/**
 * The finale (level 3, g_finale): 16 Challenge and 16 Future teams, each with 3 jury groups and 4 tables.
 *
 * Day 2 is the same for both programs up to judging round 6: two judging rounds run alongside one game
 * round. In round k the teams of judging round 2k−1 (judged first) play at the end, those of judging
 * round 2k (judged afterwards) at the start. Then Challenge plays its finals, Future round 4 without judging.
 * Both programs play the one finale plan from m_match (finale = 1), stored under FIRST_PROGRAM.
 */
final class Finale
{
    public const TEAMS = 16;

    /** Level of the finale event; it always runs on two days. */
    public const LEVEL = 3;

    public const DAYS = 2;

    public const LANES = 3;

    public const TABLES = 4;

    public const JUDGING_ROUNDS = 6;

    /** Judging rounds that run alongside one game round. */
    public const JUDGING_PER_GAME_ROUND = 2;

    /** Rounds of the finale plan without the test round; Future plays all of them. */
    public const GAME_ROUNDS = 4;

    /** Challenge plays rounds 1–3 and then its finals. */
    public const CHALLENGE_GAME_ROUNDS = 3;

    /** The finale plan is stored under Challenge; Future reads the same plan. */
    public const FIRST_PROGRAM = FirstProgram::CHALLENGE;

    /** Days of an event: the finale has two, every other event one (DRAHT knows no end date). */
    public static function daysForLevel(int|string|null $level): int
    {
        return (int) $level === self::LEVEL ? self::DAYS : 1;
    }

    /** Game round that a judging round runs alongside. */
    public static function gameRoundForJudgingBlock(int $block): ?int
    {
        return $block >= 1 && $block <= self::JUDGING_ROUNDS
            ? intdiv($block + 1, self::JUDGING_PER_GAME_ROUND)
            : null;
    }

    /** @return array<int, int> judging round => game round */
    public static function coupling(): array
    {
        $coupling = [];
        foreach (range(1, self::JUDGING_ROUNDS) as $block) {
            $coupling[$block] = self::gameRoundForJudgingBlock($block);
        }

        return $coupling;
    }

    /**
     * The first judging round of a game round: its teams play at the end of the round, so the round waits
     * for them. The second one only waits for its teams' early matches.
     */
    public static function judgedBeforeGameRound(int $block): bool
    {
        return $block % self::JUDGING_PER_GAME_ROUND === 1;
    }

    /** Game rounds a program plays on day 2. */
    public static function gameRounds(FirstProgram $program): int
    {
        return $program === FirstProgram::FUTURE_8 ? self::GAME_ROUNDS : self::CHALLENGE_GAME_ROUNDS;
    }
}
