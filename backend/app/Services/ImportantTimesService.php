<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\ProgramCatalog;
use App\Support\ProgramPresence;
use Illuminate\Support\Facades\DB;

final class ImportantTimesService
{
    private const SHARED_END_CODE = 'g_end';

    private const PROGRAM_END_CODES = ['e_end', 'c_end', 'f8_end'];

    /**
     * @return array<string, mixed>
     */
    public function forEvent(int $eventId): array
    {
        $plan = DB::table('plan')
            ->where('event', $eventId)
            ->select('id', 'last_change')
            ->first();

        if (! $plan) {
            return [
                'error' => 'Kein Plan für dieses Event gefunden',
                '_status' => 404,
            ];
        }

        return $this->buildPayload((int) $plan->id, (string) $plan->last_change, allDays: true);
    }

    /**
     * @param  bool  $allDays  All days of the event (finale: two). Off: first day only, as the team list prints it.
     * @return array<string, mixed>
     */
    public function buildPayload(int $planId, string $lastChange, bool $withActivityIds = false, bool $allDays = false): array
    {
        $eventId = (int) (DB::table('plan')->where('id', $planId)->value('event') ?? 0);
        $attachedProgramIds = ProgramPresence::attachedProgramIds($eventId);

        if ($attachedProgramIds === []) {
            return [
                'plan_id' => $planId,
                'last_change' => $lastChange,
                'lanes' => [],
            ];
        }

        $laneShells = $this->buildLaneShells($attachedProgramIds);
        $laneTimes = array_fill_keys(array_keys($laneShells), []);

        $programsByDay = $allDays ? $this->programsByDay($planId) : [];

        foreach ($this->fetchPublicActivities($planId, $eventId, $allDays) as $row) {
            $firstProgram = $row->first_program !== null ? (int) $row->first_program : FirstProgram::JOINT->value;
            $isJoint = $firstProgram === FirstProgram::JOINT->value;

            $entry = [
                'value' => (string) $row->start,
                'label' => (string) $row->label,
                'joint' => $isJoint,
                'code' => (string) $row->code,
                'explore_group' => $row->explore_group !== null ? (int) $row->explore_group : null,
            ];
            if ($withActivityIds) {
                $entry['activity_id'] = (int) $row->activity_id;
            }

            $targetIds = $isJoint
                ? ($allDays ? $this->jointTargets((string) $row->code, substr((string) $row->start, 0, 10), array_keys($laneShells), $programsByDay) : array_keys($laneShells))
                : (isset($laneShells[$firstProgram]) ? [$firstProgram] : []);

            foreach ($targetIds as $programId) {
                $laneTimes[$programId][] = $entry;
            }
        }

        $lanes = [];
        foreach ($laneShells as $programId => $shell) {
            $times = $this->resolveTimes($laneTimes[$programId] ?? [], $allDays);
            if ($times === []) {
                continue;
            }

            usort($times, fn (array $a, array $b) => strtotime($a['value']) <=> strtotime($b['value']));

            $lanes[] = [
                'program_id' => $programId,
                'name' => $shell['name'],
                'official_name' => ProgramCatalog::officialNameHtml($programId, $shell['name']),
                'sequence' => $shell['sequence'],
                'color_hex' => $shell['color_hex'],
                'times' => $times,
            ];
        }

        usort($lanes, fn (array $a, array $b) => ($a['sequence'] <=> $b['sequence']) ?: ($a['program_id'] <=> $b['program_id']));

        return [
            'plan_id' => $planId,
            'last_change' => $lastChange,
            'lanes' => $lanes,
        ];
    }

    /**
     * Which lanes a joint activity belongs to: a joint code names its programs (c+f8_opening is for
     * Challenge and Future 8+ only), and a program only gets joint times on days it has something on
     * (the finale: Explore is there on day 2 only).
     *
     * @param  list<int>  $laneIds
     * @param  array<string, array<int, true>>  $programsByDay
     * @return list<int>
     */
    private function jointTargets(string $code, string $day, array $laneIds, array $programsByDay): array
    {
        $targets = $laneIds;

        if (preg_match('/^([a-z0-9]+(?:\+[a-z0-9]+)+)_/', $code, $match) === 1) {
            $named = [];
            foreach (explode('+', $match[1]) as $prefix) {
                $program = match ($prefix) {
                    'e' => FirstProgram::EXPLORE->value,
                    'c' => FirstProgram::CHALLENGE->value,
                    'f8' => FirstProgram::FUTURE_8->value,
                    default => null,
                };
                if ($program !== null) {
                    $named[] = $program;
                }
            }
            $targets = array_values(array_intersect($targets, $named));
        }

        if (isset($programsByDay[$day])) {
            $onTheDay = array_values(array_filter($targets, fn (int $id): bool => isset($programsByDay[$day][$id])));
            $targets = $onTheDay !== [] ? $onTheDay : $targets;
        }

        return $targets;
    }

    /**
     * @return array<string, array<int, true>> day => programs with any activity on that day
     */
    private function programsByDay(int $planId): array
    {
        $rows = DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
            ->leftJoin('extra_block as peb', 'peb.id', '=', 'a.extra_block')
            ->where('ag.plan', $planId)
            ->get(['a.start', DB::raw('COALESCE(peb.first_program, atd.first_program) as first_program')]);

        $byDay = [];
        foreach ($rows as $row) {
            if ($row->first_program !== null && (int) $row->first_program > 0) {
                $byDay[substr((string) $row->start, 0, 10)][(int) $row->first_program] = true;
            }
        }

        return $byDay;
    }

    /**
     * @param  list<array<string, mixed>>  $times
     * @return list<array<string, mixed>>
     */
    private function resolveTimes(array $times, bool $allDays): array
    {
        usort($times, fn (array $a, array $b) => strtotime($a['value']) <=> strtotime($b['value']));

        return $this->resolveEnds($allDays ? $this->firstBriefingsOnly($times) : $times);
    }

    /**
     * Briefings can repeat on the next day (finale). Only the first of each kind counts. The day-1 and
     * the later variant of one briefing are one kind (j_briefing_day_1, j_briefing). Expects time order.
     *
     * @param  list<array<string, mixed>>  $times
     * @return list<array<string, mixed>>
     */
    private function firstBriefingsOnly(array $times): array
    {
        $seen = [];
        $kept = [];
        foreach ($times as $time) {
            if (preg_match('/(^|_)briefing(_day_1)?$/', $time['code']) === 1) {
                $kind = preg_replace('/_day_1$/', '', $time['code']);
                if (isset($seen[$kind])) {
                    continue;
                }
                $seen[$kind] = true;
            }
            $kept[] = $time;
        }

        return $kept;
    }

    /**
     * A lane with its own program end drops the shared end of the event. Plans generated before
     * program ends existed keep the shared one. Two Explore ends are told apart by group.
     *
     * @param  list<array<string, mixed>>  $times
     * @return list<array<string, mixed>>
     */
    private function resolveEnds(array $times): array
    {
        $isProgramEnd = fn (array $time): bool => in_array($time['code'], self::PROGRAM_END_CODES, true);
        $programEnds = count(array_filter($times, $isProgramEnd));

        $resolved = [];
        foreach ($times as $time) {
            if ($programEnds > 0 && $time['code'] === self::SHARED_END_CODE) {
                continue;
            }
            if ($programEnds > 1 && $isProgramEnd($time)) {
                $time['label'] = $time['explore_group'] === 1 ? 'Ende Vormittag ca.' : 'Ende Nachmittag ca.';
            }
            unset($time['code'], $time['explore_group']);
            $resolved[] = $time;
        }

        return $resolved;
    }

    /**
     * @param  list<int>  $attachedProgramIds
     * @return array<int, array{name: string, sequence: int, color_hex: string|null}>
     */
    private function buildLaneShells(array $attachedProgramIds): array
    {
        $rows = DB::table('m_first_program')
            ->whereIn('id', $attachedProgramIds)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get(['id', 'name', 'display_name', 'sequence', 'color_hex']);

        $shells = [];
        foreach ($rows as $row) {
            $shells[(int) $row->id] = [
                'name' => (string) ($row->display_name ?: $row->name),
                'sequence' => (int) $row->sequence,
                'color_hex' => $row->color_hex !== null ? (string) $row->color_hex : null,
            ];
        }

        return $shells;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object{activity_id: int, start: string, code: string, explore_group: int|null, label: string, first_program: int|null}>
     */
    private function fetchPublicActivities(int $planId, int $eventId, bool $allDays): \Illuminate\Support\Collection
    {
        $query = DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
            ->leftJoin('extra_block as peb', 'peb.id', '=', 'a.extra_block')
            ->join('plan as p', 'p.id', '=', 'ag.plan')
            ->join('event as e', 'e.id', '=', 'p.event')
            ->where('ag.plan', $planId)
            ->where('a.public_time', true)
            ->orderBy('a.start');

        if ($allDays) {
            $event = DB::table('event')->where('id', $eventId)->first(['date', 'days']);
            if ($event?->date !== null) {
                $first = substr((string) $event->date, 0, 10);
                $last = date('Y-m-d', strtotime($first.' +'.(max(1, (int) $event->days) - 1).' days'));
                $query->whereBetween('a.start', [$first.' 00:00:00', $last.' 23:59:59']);

                return $this->selectPublicActivities($query);
            }
        }

        return $this->selectPublicActivities($query->whereRaw('DATE(a.start) = DATE(e.date)'));
    }

    private function selectPublicActivities(\Illuminate\Database\Query\Builder $query): \Illuminate\Support\Collection
    {
        return $query->get([
            'a.id as activity_id',
            'a.start as start',
            'atd.code as code',
            'a.explore_group as explore_group',
            DB::raw("CASE WHEN peb.type IN ('free', 'afternoon') THEN COALESCE(peb.name, atd.name) ELSE atd.name END as label"),
            DB::raw('COALESCE(peb.first_program, atd.first_program) as first_program'),
        ]);
    }
}
