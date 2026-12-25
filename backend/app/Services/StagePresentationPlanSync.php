<?php

namespace App\Services;

use App\Support\StagePresentationBlock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Writes the locked stage selection into the plan, where the online schedule reads it. The only place that does.
 *
 * The selection itself stays in stage_presentation. Activities hold plan numbers, so this runs again after
 * every generation and whenever teams get other numbers.
 */
class StagePresentationPlanSync
{
    public function applyToPlan(int $planId): void
    {
        $eventId = (int) DB::table('plan')->where('id', $planId)->value('event');
        if ($eventId === 0 || ! Schema::hasTable('stage_presentation')) {
            return;
        }

        $locked = DB::table('stage_presentation')
            ->where('event', $eventId)
            ->where('locked', true)
            ->pluck('id', 'first_program');

        DB::transaction(function () use ($planId, $locked) {
            foreach (array_keys(StagePresentationBlock::CODES) as $programId) {
                $activities = $this->activities($planId, $programId);
                if ($activities->isEmpty()) {
                    continue;
                }
                $stageId = $locked->get($programId);
                if ($stageId === null) {
                    $this->clear($activities);
                } elseif ($this->fits($planId, $programId)) {
                    $this->fill($planId, $programId, (int) $stageId, $activities);
                }
            }
        });
    }

    /** False for plans from before single presentations and after the number was changed: generate again. */
    public function fits(int $planId, int $programId): bool
    {
        $code = StagePresentationBlock::CODES[$programId] ?? null;
        if ($code === null) {
            return false;
        }

        $parameter = DB::table('m_parameter as p')
            ->leftJoin('plan_param_value as v', function ($join) use ($planId) {
                $join->on('v.parameter', '=', 'p.id')->where('v.plan', '=', $planId);
            })
            ->where('p.name', $code)
            ->selectRaw('COALESCE(v.set_value, p.value) as value')
            ->value('value');

        return (int) $parameter > 0 && $this->activities($planId, $programId)->count() === (int) $parameter;
    }

    /** @return Collection<int, object> In the order of the presentations. */
    private function activities(int $planId, int $programId): Collection
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $planId)
            ->where('d.code', StagePresentationBlock::CODES[$programId])
            ->orderBy('a.start')
            ->orderBy('a.id')
            ->get(['a.id', 'a.jury_team']);
    }

    /** @param  Collection<int, object>  $activities */
    private function clear(Collection $activities): void
    {
        $filled = $activities->whereNotNull('jury_team')->pluck('id')->all();
        if ($filled !== []) {
            DB::table('activity')->whereIn('id', $filled)->update(['jury_team' => null]);
        }
    }

    /** @param  Collection<int, object>  $activities */
    private function fill(int $planId, int $programId, int $stageId, Collection $activities): void
    {
        $numbers = DB::table('stage_presentation_team as s')
            ->join('team as t', 't.id', '=', 's.team')
            ->join('team_plan as tp', 'tp.team', '=', 't.id')
            ->where('s.stage_presentation', $stageId)
            ->where('t.first_program', $programId)
            ->where('tp.plan', $planId)
            ->pluck('tp.team_number_plan', 's.slot');

        foreach ($activities as $index => $activity) {
            $number = (int) $numbers->get($index + 1, 0) ?: null;
            if ($number !== ($activity->jury_team === null ? null : (int) $activity->jury_team)) {
                DB::table('activity')->where('id', $activity->id)->update(['jury_team' => $number]);
            }
        }
    }
}
