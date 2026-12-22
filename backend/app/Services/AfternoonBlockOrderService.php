<?php

namespace App\Services;

use App\Core\MatchPlanCatalogLoader;
use App\Enums\FirstProgram;
use App\Models\AfternoonBlockOrder;
use App\Models\ExtraBlock;
use App\Models\Plan;
use App\Support\ExtraBlockActivityTypeCode;
use App\Support\FutureRounds;
use App\Support\PlanParameter;
use App\Support\ProgramPresence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AfternoonBlockOrderService
{
    public function catalogBlocks(int $planId): Collection
    {
        $eventLevel = $this->eventLevel($planId);

        $blocks = DB::table('m_activity_type_detail as d')
            ->leftJoin('m_first_program as p', 'd.first_program', '=', 'p.id')
            ->join('m_activity_type as t', 'd.activity_type', '=', 't.id')
            ->leftJoin('m_parameter as mp', 'd.afternoon_parameter', '=', 'mp.id')
            ->whereNotNull('d.afternoon_chain')
            ->whereIn('t.first_program', function ($query) use ($planId) {
                $query->select('event_program.first_program')
                    ->from('event_program')
                    ->join('plan', 'plan.event', '=', 'event_program.event')
                    ->where('plan.id', $planId);
            })
            ->where(function ($query) use ($eventLevel) {
                $query->whereNull('d.afternoon_parameter')
                    ->orWhere(function ($query) use ($eventLevel) {
                        $query->where('mp.context', 'afternoon')
                            ->where('mp.level', '<=', $eventLevel);
                    })
                    ->when($eventLevel === 3, function ($query) {
                        $query->orWhere('d.code', 'r_final_16');
                    });
            })
            ->orderBy('d.afternoon_default')
            ->orderBy('d.id')
            ->get([
                'd.id',
                'd.code',
                'd.name',
                'd.name_preview',
                'd.afternoon_chain',
                'd.afternoon_default',
                'd.afternoon_parameter',
                'd.first_program',
                'p.name as program',
            ])
            ->map(function ($block) {
                $block->id = (int) $block->id;
                $block->afternoon_chain = (int) $block->afternoon_chain;
                $block->afternoon_default = $block->afternoon_default !== null
                    ? (int) $block->afternoon_default
                    : null;
                $block->afternoon_parameter = $block->afternoon_parameter !== null
                    ? (int) $block->afternoon_parameter
                    : null;
                $block->first_program = $block->first_program !== null ? (int) $block->first_program : null;
                return $block;
            });

        $params = $this->planParameters($planId);
        $blocks = $blocks->concat($this->ownBlockRows($planId, $eventLevel, $params));

        $maxRound = $this->futureCatalogMaxRound($params);

        return $blocks->filter(function ($block) use ($maxRound) {
            $code = (string) $block->code;
            if ($code === 'f8_round_4') {
                return $maxRound !== null && $maxRound >= 4;
            }
            if ($code === 'f8_round_5') {
                return $maxRound !== null && $maxRound >= 5;
            }

            return true;
        })->values();
    }

    /**
     * List rows of the planner's own blocks: one on the shared stage, carrying the program chosen
     * on the block, or one per program with separate rooms.
     * Not at the finale, and not without a Challenge-shaped program (Explore alone has no Nachmittag).
     */
    private function ownBlockRows(int $planId, int $eventLevel, ?PlanParameter $params): Collection
    {
        $programs = array_intersect(
            ProgramPresence::attachedProgramIdsForPlan($planId),
            array_keys(ProgramPresence::CHALLENGE_SHAPED),
        );
        if ($eventLevel === 3 || $programs === []) {
            return collect();
        }

        $separate = count($programs) > 1 && (bool) $params?->get('g_separate_rooms', false);
        $rows = DB::table('m_activity_type_detail')
            ->whereIn('code', $separate
                ? array_keys(ExtraBlockActivityTypeCode::AFTERNOON_SEPARATE)
                : [ExtraBlockActivityTypeCode::AFTERNOON_SHARED])
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'name_preview', 'afternoon_default']);
        if ($rows->isEmpty()) {
            return $rows;
        }

        $programByCode = $separate
            ? ExtraBlockActivityTypeCode::AFTERNOON_SEPARATE
            : [ExtraBlockActivityTypeCode::AFTERNOON_SHARED => (int) ExtraBlock::query()
                ->where('plan', $planId)
                ->where('type', 'afternoon')
                ->where('separate_rooms', false)
                ->value('first_program')];
        $programNames = DB::table('m_first_program')->pluck('name', 'id');

        return $rows->map(function ($row) use ($programByCode, $programNames) {
            $program = $programByCode[$row->code];
            $row->id = (int) $row->id;
            $row->afternoon_chain = 0;
            $row->afternoon_default = $row->afternoon_default !== null ? (int) $row->afternoon_default : null;
            $row->afternoon_parameter = null;
            $row->first_program = $program > 0 ? $program : null;
            $row->program = $programNames[$program] ?? null;

            return $row;
        });
    }

    private function planParameters(int $planId): ?PlanParameter
    {
        try {
            return PlanParameter::load($planId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Catalog match-plan max(round) for this plan's Future key, or null if unknown.
     */
    private function futureCatalogMaxRound(?PlanParameter $params): ?int
    {
        if ($params === null) {
            return null;
        }

        try {
            $teams = (int) $params->get('f8_teams', 0);
            $lanes = (int) $params->get('f8_lanes', 0);
            $tables = (int) $params->get('f8_fields', 0);
            if ($teams < 1 || $lanes < 1 || $tables < 1) {
                return null;
            }

            return (new MatchPlanCatalogLoader)->peekMaxRound(
                FirstProgram::FUTURE_8,
                $teams,
                $lanes,
                $tables,
                FutureRounds::fromParams($params),
                (bool) $params->get('g_finale', false),
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Write catalog Nachmittag order (afternoon_default) onto a new plan.
     * saveOrder() skips a catalog-matching list; first-use still needs the rows.
     */
    public function writeDefaultOrder(int $planId): void
    {
        $catalogIds = $this->catalogBlocks($planId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        AfternoonBlockOrder::query()->where('plan', $planId)->delete();

        if ($catalogIds === []) {
            return;
        }

        $rows = [];
        foreach ($catalogIds as $sequence => $detailId) {
            $rows[] = [
                'plan' => $planId,
                'activity_type_detail' => $detailId,
                'sequence' => $sequence,
            ];
        }
        AfternoonBlockOrder::query()->insert($rows);
    }

    public function resolvedBlocks(int $planId): Collection
    {
        $catalog = $this->catalogBlocks($planId);
        $savedIds = AfternoonBlockOrder::query()
            ->where('plan', $planId)
            ->orderBy('sequence')
            ->orderBy('id')
            ->pluck('activity_type_detail')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($savedIds === []) {
            return $catalog;
        }

        return $this->mergeSavedOrder($catalog, $savedIds);
    }

    public function saveOrder(int $planId, array $ids): Collection
    {
        Plan::findOrFail($planId);

        $catalog = $this->catalogBlocks($planId);
        $resolved = $this->mergeSavedOrder($catalog, array_map('intval', $ids));

        $catalogIds = $catalog->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $resolvedIds = $resolved->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        DB::transaction(function () use ($planId, $catalogIds, $resolvedIds) {
            AfternoonBlockOrder::query()->where('plan', $planId)->delete();

            if ($resolvedIds === $catalogIds) {
                return;
            }

            $rows = [];
            foreach ($resolvedIds as $sequence => $detailId) {
                $rows[] = [
                    'plan' => $planId,
                    'activity_type_detail' => $detailId,
                    'sequence' => $sequence,
                ];
            }
            AfternoonBlockOrder::query()->insert($rows);
        });

        return $resolved;
    }

    /**
     * Keep saved ids that still exist in catalog, then append new catalog blocks
     * in afternoon_default order. Repair afternoon_chain inversions afterwards.
     *
     * @param  list<int>  $savedIds
     */
    private function mergeSavedOrder(Collection $catalog, array $savedIds): Collection
    {
        $byId = $catalog->keyBy(fn ($block) => (int) $block->id);
        $used = [];
        $result = collect();

        foreach ($savedIds as $id) {
            $block = $byId->get($id);
            if ($block && ! isset($used[$id])) {
                $result->push($block);
                $used[$id] = true;
            }
        }

        foreach ($catalog as $block) {
            $id = (int) $block->id;
            if (! isset($used[$id])) {
                $result->push($block);
            }
        }

        return $this->repairChains($result);
    }

    private function repairChains(Collection $blocks): Collection
    {
        $list = $blocks->values()->all();
        $limit = max(1, count($list) * count($list));

        for ($n = 0; $n < $limit; $n++) {
            $indexById = [];
            foreach ($list as $i => $block) {
                $indexById[(int) $block->id] = $i;
            }

            $moved = false;
            foreach ($list as $i => $block) {
                $previousId = (int) $block->afternoon_chain;
                if ($previousId === 0 || ! isset($indexById[$previousId])) {
                    continue;
                }
                $previousIndex = $indexById[$previousId];
                if ($i > $previousIndex) {
                    continue;
                }

                $item = array_splice($list, $i, 1)[0];
                $insertAt = $i < $previousIndex ? $previousIndex : $previousIndex + 1;
                array_splice($list, $insertAt, 0, [$item]);
                $moved = true;
                break;
            }

            if (! $moved) {
                break;
            }
        }

        return collect($list)->values();
    }

    private function eventLevel(int $planId): int
    {
        $level = Plan::query()
            ->where('plan.id', $planId)
            ->join('event', 'plan.event', '=', 'event.id')
            ->value('event.level');

        return (int) $level;
    }
}
