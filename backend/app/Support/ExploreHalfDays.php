<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Which half of the day an Explore team is in, when both Explore groups have teams. */
final class ExploreHalfDays
{
    /**
     * Team id => 1 (morning) or 2 (afternoon); empty unless both Explore groups have teams.
     * Reads the two counts itself: loading PlanParameter cleans up plan data, which a public GET must not do.
     *
     * @return array<int, int>
     */
    public static function byTeamId(int $eventId): array
    {
        $planId = DB::table('plan')->where('event', $eventId)->min('id');
        if ($planId === null) {
            return [];
        }

        $counts = DB::table('m_parameter')
            ->leftJoin('plan_param_value', function ($join) use ($planId) {
                $join->on('plan_param_value.parameter', '=', 'm_parameter.id')->where('plan_param_value.plan', $planId);
            })
            ->whereIn('m_parameter.name', ['e1_teams', 'e2_teams'])
            ->get(['m_parameter.name', 'm_parameter.value', 'plan_param_value.set_value'])
            ->mapWithKeys(fn ($row) => [$row->name => (int) ($row->set_value ?? $row->value)]);
        $morning = $counts['e1_teams'] ?? 0;
        $afternoon = $counts['e2_teams'] ?? 0;
        if ($morning < 1 || $afternoon < 1) {
            return [];
        }

        return DB::table('team_plan')
            ->where('plan', $planId)
            ->whereBetween('team_number_plan', [1, $morning + $afternoon])
            ->pluck('team_number_plan', 'team')
            ->map(fn ($number) => (int) $number <= $morning ? 1 : 2)
            ->all();
    }

    /**
     * The same by the registration number (team_number_hot) that the public team lists carry as ref.
     *
     * @return array<string, int>
     */
    public static function byRef(int $eventId, int $exploreProgramId): array
    {
        $byTeam = self::byTeamId($eventId);
        if ($byTeam === []) {
            return [];
        }

        $refs = DB::table('team')
            ->where('event', $eventId)
            ->where('first_program', $exploreProgramId)
            ->whereIn('id', array_keys($byTeam))
            ->whereNotNull('team_number_hot')
            ->pluck('team_number_hot', 'id');

        $result = [];
        foreach ($refs as $teamId => $ref) {
            $result[(string) $ref] = $byTeam[(int) $teamId];
        }

        return $result;
    }
}
