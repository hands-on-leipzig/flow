<?php

namespace App\Services;

use App\Models\QPlan;
use App\Support\ProgramPresence;
use Illuminate\Support\Facades\DB;

/** The list of Admin → Plan Qualität. Reads everything in a few queries and changes nothing. */
class PlanQualityListService
{
    public function __construct(
        private readonly EventTitleService $eventTitles,
        private readonly QualityEvaluatorService $evaluator,
    ) {}

    /**
     * Events whose latest plan has Challenge or Future 8+. Others have no quality to show.
     *
     * @return list<array<string, mixed>>
     */
    public function events(int $seasonId): array
    {
        $latestPlans = DB::table('plan')->selectRaw('event, MAX(id) as id')->groupBy('event');

        $rows = DB::table('event')
            ->join('regional_partner', 'regional_partner.id', '=', 'event.regional_partner')
            ->joinSub($latestPlans, 'latest', 'latest.event', '=', 'event.id')
            ->join('plan', 'plan.id', '=', 'latest.id')
            ->where('event.season', $seasonId)
            ->where('regional_partner.name', 'not like', '%QPlan RP%')
            ->orderBy('event.date')
            ->orderBy('event.id')
            ->get([
                'event.id as event_id',
                'event.name as event_name',
                'event.level as event_level',
                'event.date as event_date',
                'regional_partner.id as regional_partner_id',
                'regional_partner.name as regional_partner_name',
                'plan.id as plan_id',
                'plan.last_change as last_change',
            ]);

        $planIds = $rows->pluck('plan_id')->map(fn ($id) => (int) $id)->all();
        $attached = $this->programsByEvent($rows->pluck('event_id')->all());
        $teams = $this->teamsByPlan($planIds);
        $qPlans = $this->latestQPlans($planIds);

        $events = [];
        foreach ($rows as $row) {
            $planId = (int) $row->plan_id;
            $eventPrograms = $attached[(int) $row->event_id] ?? [];

            $programs = [];
            foreach ($eventPrograms as $program) {
                $programId = (int) $program->id;
                // Same rule as ProgramPresence: attached to the event and planned with teams.
                if (($teams[$planId][$programId] ?? 0) < 1) {
                    continue;
                }
                $qPlan = $qPlans[$planId.'_'.$programId] ?? null;
                $stale = $this->evaluator->isQPlanStale($row, $qPlan);
                $programs[] = [
                    'first_program' => $programId,
                    'label' => (string) ($program->display_name ?: $program->name),
                    'q_plan' => $qPlan?->toArray(),
                    'stale' => $stale,
                    'stale_reason' => $stale ? ($qPlan === null ? 'missing' : 'plan_changed') : null,
                ];
            }
            if ($programs === []) {
                continue;
            }

            $events[] = [
                'event_id' => (int) $row->event_id,
                'event_name' => $this->eventTitles->getEventTitleShort((object) [
                    'name' => $row->event_name,
                    'level' => $row->event_level ?? 0,
                    'programs' => array_map(static fn (object $p) => (object) ['name' => $p->name], $eventPrograms),
                ]),
                'event_date' => $row->event_date !== null ? substr((string) $row->event_date, 0, 10) : null,
                'event_level' => (int) ($row->event_level ?? 0),
                'regional_partner_id' => (int) $row->regional_partner_id,
                'regional_partner_name' => $row->regional_partner_name,
                'plan_id' => $planId,
                'programs' => $programs,
            ];
        }

        return $events;
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, list<object>> programs in catalog order
     */
    private function programsByEvent(array $eventIds): array
    {
        return DB::table('event_program')
            ->join('m_first_program', 'm_first_program.id', '=', 'event_program.first_program')
            ->whereIn('event_program.event', $eventIds)
            ->orderBy('m_first_program.sequence')
            ->orderBy('m_first_program.id')
            ->get(['event_program.event', 'm_first_program.id', 'm_first_program.name', 'm_first_program.display_name'])
            ->groupBy('event')
            ->map(static fn ($programs) => $programs->all())
            ->all();
    }

    /**
     * @param  list<int>  $planIds
     * @return array<int, array<int, int>> plan => program => planned teams
     */
    private function teamsByPlan(array $planIds): array
    {
        $programByName = [];
        foreach (ProgramPresence::CHALLENGE_SHAPED as $programId => $definition) {
            $programByName[$definition['teams']] = $programId;
        }
        $parameters = DB::table('m_parameter')->whereIn('name', array_keys($programByName))->get(['id', 'name', 'value']);
        $stored = DB::table('plan_param_value')
            ->whereIn('plan', $planIds)
            ->whereIn('parameter', $parameters->pluck('id'))
            ->whereNotNull('set_value')
            ->get(['plan', 'parameter', 'set_value'])
            ->mapWithKeys(static fn (object $value) => [$value->plan.'_'.$value->parameter => (int) $value->set_value]);

        $teams = [];
        foreach ($planIds as $planId) {
            foreach ($parameters as $parameter) {
                $teams[$planId][$programByName[$parameter->name]] = $stored[$planId.'_'.$parameter->id] ?? (int) $parameter->value;
            }
        }

        return $teams;
    }

    /**
     * @param  list<int>  $planIds
     * @return array<string, QPlan> "plan_program" => latest calculated result
     */
    private function latestQPlans(array $planIds): array
    {
        return QPlan::query()
            ->whereIn('plan', $planIds)
            ->where('calculated', 1)
            ->orderBy('id')
            ->get()
            ->keyBy(static fn (QPlan $qPlan) => $qPlan->getRawOriginal('plan').'_'.$qPlan->first_program)
            ->all();
    }
}
