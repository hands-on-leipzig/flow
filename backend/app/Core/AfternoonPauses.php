<?php

namespace App\Core;

use App\Support\ExtraBlockActivityTypeCode;
use App\Support\PlanParameter;

/**
 * The one place that decides the pause between two neighbours on the Nachmittag stage (FLOW-1649).
 *
 * A pause belongs to the transition, not to an activity: nothing is added up, the larger candidate wins.
 * The activities themselves only move the clock by their own duration.
 */
final class AfternoonPauses
{
    /** At least this much before and after every game round. */
    public const AROUND_GAMES = 5;

    public const RESEARCH_TO_AWARDS = 5;

    /** Research on stage => parameter for the change between games and this research, both ways. */
    private const RESEARCH = [
        'c_presentations' => 'c_ready_presentations',
        'f8_presentations' => 'f8_ready_presentations',
    ];

    public function __construct(private readonly PlanParameter $params)
    {
    }

    /** Minutes between two activities, by m_activity_type_detail.code. */
    public function between(string $from, string $to): int
    {
        if ($this->bringsOwnPauses($from) || $this->bringsOwnPauses($to)) {
            return 0;
        }

        $fromResearch = self::RESEARCH[$from] ?? null;
        $toResearch = self::RESEARCH[$to] ?? null;

        if ($fromResearch !== null && $toResearch !== null) {
            return 0;
        }

        $change = $fromResearch ?? $toResearch;

        return $change === null
            ? self::AROUND_GAMES
            : max(self::AROUND_GAMES, (int) $this->params->get($change));
    }

    /** Minutes between the last activity and the awards. After games the program that played last decides. */
    public function beforeAwards(string $last): int
    {
        if ($this->bringsOwnPauses($last)) {
            return 0;
        }

        if (isset(self::RESEARCH[$last])) {
            return self::RESEARCH_TO_AWARDS;
        }

        $change = str_starts_with($last, 'f8_') ? 'f8_ready_awards' : 'c_ready_awards';

        return max(self::AROUND_GAMES, (int) $this->params->get($change));
    }

    /** The planner's own block carries the pauses on both of its sides, whatever its neighbours are. */
    private function bringsOwnPauses(string $code): bool
    {
        return in_array($code, ExtraBlockActivityTypeCode::allAfternoonCodes(), true);
    }
}
