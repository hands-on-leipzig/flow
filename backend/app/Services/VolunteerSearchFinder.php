<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\VolunteerSearch;
use Illuminate\Support\Facades\DB;

/**
 * Approximate times for the search of match plans: from the plans of the last mass test of the same combination.
 * A new match plan moves teams, not times, so these stay right after the plans have been replaced.
 */
class VolunteerSearchFinder
{
    /** With fewer teams everyone is busy all the time. */
    private const MIN_TEAMS = 5;

    public function __construct(private readonly VolunteerTeams $volunteers, private readonly MatchPlanRules $rules) {}

    /** Null with an even team count, too few teams or no plans to take the times from. */
    public function find(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds): ?VolunteerSearch
    {
        if ($teams % 2 === 0 || $teams < self::MIN_TEAMS) {
            return null;
        }

        $perRound = $this->rules->matchesPerRound($teams);
        $timetables = [];
        foreach ($this->plans($program, $teams, $lanes, $tables, $gameRounds) as $plan) {
            $timetable = $this->volunteers->timetable($plan, $program->value);
            if ($timetable !== null
                && count($timetable['times']) === $gameRounds + 1
                && array_filter($timetable['times'], static fn ($times) => count($times) !== $perRound) === []) {
                $timetables[] = $timetable;
            }
        }

        return $timetables === [] ? null : new VolunteerSearch($teams, $gameRounds + 1, $perRound, $timetables);
    }

    /** @return list<int> plan ids of the last mass test with this combination */
    private function plans(FirstProgram $program, int $teams, int $lanes, int $tables, int $gameRounds): array
    {
        $plans = DB::table('q_plan')
            ->join('q_run', 'q_run.id', '=', 'q_plan.q_run')
            ->where('q_run.qplans_total', '>', 1) // not the check of a single plan
            ->where('q_plan.first_program', $program->value)
            ->where('q_plan.c_teams', $teams)
            ->where('q_plan.j_lanes', $lanes)
            ->where('q_plan.r_tables', $tables)
            ->join('match', fn ($join) => $join->on('match.plan', '=', 'q_plan.plan')->on('match.first_program', '=', 'q_plan.first_program'))
            ->groupBy('q_plan.plan', 'q_plan.q_run')
            ->get(['q_plan.plan', 'q_plan.q_run', DB::raw('max(round) as max_round')])
            ->filter(fn ($row) => (int) $row->max_round === $gameRounds);

        return $plans->where('q_run', $plans->max('q_run'))->pluck('plan')->map(fn ($plan) => (int) $plan)->values()->all();
    }
}
