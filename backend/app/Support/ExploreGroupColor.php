<?php

namespace App\Support;

/**
 * Two Explore groups on one day: dark blue for the morning, light blue for the afternoon,
 * the same two blues as in Teams > Reihenfolge and the online plan.
 */
final class ExploreGroupColor
{
    public const MORNING = '#1e40af';

    public const AFTERNOON = '#93c5fd';

    /** True when both Explore groups have teams. */
    public static function twoGroups(PlanParameter $params): bool
    {
        return (int) $params->get('e1_teams', 0) > 0 && (int) $params->get('e2_teams', 0) > 0;
    }

    /** Color of the n-th Explore team (counted over both groups), or null with one group. */
    public static function forTeam(PlanParameter $params, int $team): ?string
    {
        return self::forIndex($params, $team, (int) $params->get('e1_teams', 0));
    }

    /** Color of the n-th Explore judge group (counted over both groups), or null with one group. */
    public static function forLane(PlanParameter $params, int $lane): ?string
    {
        return self::forIndex($params, $lane, (int) $params->get('e1_lanes', 0));
    }

    private static function forIndex(PlanParameter $params, int $index, int $firstGroupSize): ?string
    {
        if (! self::twoGroups($params)) {
            return null;
        }

        return $index <= $firstGroupSize ? self::MORNING : self::AFTERNOON;
    }
}
