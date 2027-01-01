<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\OverviewPlanStyle;
use App\Support\ExploreGroupColor;
use App\Support\PlanParameter;
use App\Support\PreviewGridOverlapResolver;
use App\Support\PreviewTeamLabels;
use App\Support\ProgramCatalog;
use App\Support\ProgramPresence;
use App\Support\RoleDifferentiation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Überblick-style roles preview: 5-minute activity grid, param-driven lane/table/table_pair columns.
 * Cell text is the activity name plus team number " (Txx)" when a team is assigned.
 * Txx has a native title with the team name (or "Fehlendes Team").
 * Every slot block gets a column per program; teams that start together share one cell.
 */
class RolesPreviewGridService
{
    private const SLOT_MINUTES = 5;


    public function __construct(
        private ActivityFetcherService $activities,
        private RoleFetcherService $roleFetcher,
    ) {}

    /**
     * @return array{
     *   programs: list<array{id: int, label: string, logo: string, style_column: string, columns: list<array{key: string, title: string, style_column: string}>}>,
     *   eventsByDay: array<string, array{date: Carbon, timeSlots: list<Carbon>, events: list<array{column_key: string, start: Carbon, end: Carbon, text: string, rowspan: int, style_column: string}>}>,
     *   empty: bool,
     *   has_overlaps: bool
     * }
     */
    public function build(int $planId): array
    {
        $params = PlanParameter::load($planId);
        $presence = ProgramPresence::forPlan($planId, $params);
        $programIds = $this->programsOnPlan($presence);

        $rolesByProgram = $this->loadRoles($planId, $programIds);
        $slotEntries = $this->loadSlotEntries($planId, $programIds);
        $programs = $this->buildProgramColumns($programIds, $rolesByProgram, $params, $slotEntries);

        $flatColumns = [];
        foreach ($programs as $program) {
            foreach ($program['columns'] as $col) {
                $flatColumns[$col['key']] = $col;
            }
        }

        if ($flatColumns === []) {
            return [
                'programs' => $programs,
                'eventsByDay' => [],
                'empty' => true,
                'has_overlaps' => false,
            ];
        }

        $previewRoleIds = $this->previewRoleIds($rolesByProgram);
        $raw = $previewRoleIds === [] ? collect() : $this->activities->fetchActivities(
            plan: $planId,
            roles: $previewRoleIds,
            includeActivityMeta: true,
            includeGroupMeta: true,
            freeBlocks: false,
        );

        $activities = $raw->filter(function ($a) {
            return (int) ($a->lane ?? 0) > 0
                || (int) ($a->table_1 ?? 0) > 0
                || (int) ($a->table_2 ?? 0) > 0;
        });

        $columnIndex = $this->indexColumnsByRole($programs, $rolesByProgram);
        $visibleRolesByAtd = $this->loadVisibleRolesByActivityType($activities, $previewRoleIds);
        $teamNames = PreviewTeamLabels::namesByProgramSlot($planId);
        $placed = $this->placeActivities($activities, $columnIndex, $rolesByProgram, $visibleRolesByAtd, $teamNames);
        $placed = [...$placed, ...$this->placeSlotEntries($slotEntries, $teamNames)];

        $overlap = PreviewGridOverlapResolver::resolve($placed);
        $placed = $overlap['events'];
        $eventsByDay = $this->bucketByDay($placed);

        return [
            'programs' => $programs,
            'eventsByDay' => $eventsByDay,
            'empty' => $placed === [],
            'has_overlaps' => $overlap['has_overlaps'],
        ];
    }

    /**
     * @return list<int>
     */
    private function programsOnPlan(ProgramPresence $presence): array
    {
        $ids = [];
        foreach ([FirstProgram::EXPLORE->value, FirstProgram::CHALLENGE->value, FirstProgram::FUTURE_8->value] as $id) {
            if ($presence->programOn($id)) {
                $ids[] = $id;
            }
        }

        return $this->sortByCatalogSequence($ids);
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sortByCatalogSequence(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sequence = DB::table('m_first_program')
            ->whereIn('id', $ids)
            ->pluck('sequence', 'id');

        usort($ids, function (int $a, int $b) use ($sequence): int {
            $sa = (int) ($sequence[$a] ?? PHP_INT_MAX);
            $sb = (int) ($sequence[$b] ?? PHP_INT_MAX);
            if ($sa === $sb) {
                return $a <=> $b;
            }

            return $sa <=> $sb;
        });

        return $ids;
    }

    /**
     * @param  list<int>  $programIds
     * @return array<int, Collection<int, object>>
     */
    private function loadRoles(int $planId, array $programIds): array
    {
        if ($programIds === []) {
            return [];
        }

        $programIdSet = array_fill_keys($programIds, true);

        $roles = $this->roleFetcher->fetchRoles($planId)
            ->filter(function ($role) use ($programIdSet) {
                if ((int) $role->preview_matrix !== 1) {
                    return false;
                }
                if (! in_array($role->differentiation_parameter, ['lane', 'table', 'table_pair'], true)) {
                    return false;
                }
                $fp = $role->first_program !== null ? (int) $role->first_program : null;
                if ($fp === null || ! isset($programIdSet[$fp])) {
                    return false;
                }

                return true;
            });

        return $roles->groupBy(fn ($r) => (int) $r->first_program)->all();
    }

    /**
     * @param  array<int, Collection<int, object>>  $rolesByProgram
     * @return list<int>
     */
    private function previewRoleIds(array $rolesByProgram): array
    {
        $ids = [];
        foreach ($rolesByProgram as $roles) {
            foreach ($roles as $role) {
                $ids[] = (int) $role->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $programIds
     * @param  array<int, Collection<int, object>>  $rolesByProgram
     * @return list<array{id: int, label: string, logo: string, style_column: string, columns: list<array{key: string, title: string, style_column: string}>}>
     */
    private function buildProgramColumns(array $programIds, array $rolesByProgram, PlanParameter $params, array $slotEntries = []): array
    {
        $programs = [];

        foreach ($programIds as $programId) {
            $roles = $rolesByProgram[$programId] ?? collect();

            $styleColumn = $this->styleColumnForProgram($programId);
            $label = $this->programLabel($programId);
            $logo = $this->programLogo($programId);
            $columns = [];

            foreach ($roles as $role) {
                $count = RoleDifferentiation::optionCount($programId, (string) $role->differentiation_parameter, $params);
                if ($count < 1) {
                    continue;
                }

                $base = (string) ($role->name_short ?: $role->name);
                $exploreLanes = $programId === FirstProgram::EXPLORE->value && $role->differentiation_parameter === 'lane';
                for ($i = 1; $i <= $count; $i++) {
                    $columns[] = [
                        'key' => $this->columnKey((int) $role->id, $i),
                        'title' => $base.$i,
                        'style_column' => $styleColumn,
                        'program_id' => $programId,
                        'role_id' => (int) $role->id,
                        'index' => $i,
                        'group_color' => $exploreLanes ? ExploreGroupColor::forLane($params, $i) : null,
                    ];
                }
            }

            foreach ($slotEntries as $entry) {
                if ($entry['program_id'] !== $programId || isset($columns[$entry['column_key']])) {
                    continue;
                }
                $columns[$entry['column_key']] = [
                    'key' => $entry['column_key'],
                    'title' => $entry['name'],
                    'style_column' => $styleColumn,
                    'program_id' => $programId,
                ];
            }
            $columns = array_values($columns);

            if ($columns === []) {
                continue;
            }

            $programs[] = [
                'id' => $programId,
                'label' => $label,
                'logo' => $logo,
                'style_column' => $styleColumn,
                'columns' => $columns,
            ];
        }

        return $programs;
    }

    private function styleColumnForProgram(int $programId): string
    {
        return match ($programId) {
            FirstProgram::EXPLORE->value => 'Explore',
            FirstProgram::CHALLENGE->value => 'Challenge',
            FirstProgram::FUTURE_8->value => 'Future 8+',
            default => 'Allgemein',
        };
    }

    private function programLabel(int $programId): string
    {
        return ProgramCatalog::displayName($programId);
    }

    private function programLogo(int $programId): string
    {
        $catalogKey = match ($programId) {
            FirstProgram::EXPLORE->value => ProgramCatalog::EXPLORE,
            FirstProgram::CHALLENGE->value => ProgramCatalog::CHALLENGE,
            FirstProgram::FUTURE_8->value => 'FUTURE_8',
            default => ProgramCatalog::FALLBACK_LOGO_STEM,
        };

        return asset('flow/'.basename(ProgramCatalog::logoPath($catalogKey, 'v')));
    }

    /**
     * Teams of active slot blocks, one entry per block, program and start time. A joint block counts for every program.
     *
     * @param  list<int>  $programIds
     * @return list<array{column_key: string, name: string, program_id: int, start: Carbon, end: Carbon, teams: list<int>}>
     */
    private function loadSlotEntries(int $planId, array $programIds): array
    {
        if ($programIds === []) {
            return [];
        }

        $rows = DB::table('slot_block_team as sbt')
            ->join('extra_block as eb', 'eb.id', '=', 'sbt.extra_block')
            ->where('eb.plan', $planId)
            ->where('eb.type', 'slot')
            ->where('eb.active', true)
            ->whereNotNull('sbt.start')
            ->whereIn('sbt.first_program', $programIds)
            ->orderBy('eb.id')
            ->orderBy('sbt.start')
            ->orderBy('sbt.team_number_plan')
            ->get(['eb.id', 'eb.name', 'eb.duration', 'sbt.first_program', 'sbt.team_number_plan', 'sbt.start']);

        $entries = [];
        foreach ($rows as $row) {
            $teamNo = (int) $row->team_number_plan;
            if ($teamNo < 1) {
                continue;
            }
            $programId = (int) $row->first_program;
            $start = Carbon::parse($row->start);
            $key = $this->slotColumnKey((int) $row->id, $programId);
            $entryKey = $key.'@'.$start->format('Y-m-d H:i');
            if (! isset($entries[$entryKey])) {
                $entries[$entryKey] = [
                    'column_key' => $key,
                    'name' => trim((string) $row->name) !== '' ? trim((string) $row->name) : 'Slot',
                    'program_id' => $programId,
                    'start' => $start,
                    'end' => $start->copy()->addMinutes(max(self::SLOT_MINUTES, (int) $row->duration)),
                    'teams' => [],
                ];
            }
            $entries[$entryKey]['teams'][] = $teamNo;
        }

        return array_values($entries);
    }

    /**
     * @param  list<array{column_key: string, name: string, program_id: int, start: Carbon, end: Carbon, teams: list<int>}>  $entries
     * @param  array<int, array<int, string>>  $teamNames
     * @return list<array<string, mixed>>
     */
    private function placeSlotEntries(array $entries, array $teamNames): array
    {
        $placed = [];
        foreach ($entries as $entry) {
            $start = $entry['start'];
            $gridStart = $start->copy()->minute((int) (floor($start->minute / self::SLOT_MINUTES) * self::SLOT_MINUTES))->second(0);
            $duration = max(self::SLOT_MINUTES, (int) $start->diffInMinutes($entry['end']));
            $placed[] = $this->withTeamLabels([
                'column_key' => $entry['column_key'],
                'start' => $gridStart,
                'end' => $entry['end']->copy(),
                'text' => $entry['name'],
                'rowspan' => max(1, (int) ceil($duration / self::SLOT_MINUTES)),
                'style_column' => OverviewPlanStyle::slotStyleColumn($entry['program_id']),
            ], $entry['program_id'], $entry['teams'], $teamNames);
        }

        return $placed;
    }

    private function slotColumnKey(int $extraBlockId, int $programId): string
    {
        return 's'.$extraBlockId.'_'.$programId;
    }

    private function columnKey(int $roleId, int $index): string
    {
        return 'r'.$roleId.'_'.$index;
    }

    /**
     * @param  Collection<int, object>  $activities
     * @param  list<int>  $roleIds
     * @return array<int, array<int, true>>  activity_type_detail_id => role id set
     */
    private function loadVisibleRolesByActivityType(Collection $activities, array $roleIds): array
    {
        $atdIds = $activities
            ->map(fn ($a) => (int) ($a->activity_type_detail_id ?? 0))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($atdIds === [] || $roleIds === []) {
            return [];
        }

        $rows = DB::table('m_visibility')
            ->whereIn('activity_type_detail', $atdIds)
            ->whereIn('role', $roleIds)
            ->get(['activity_type_detail', 'role']);

        $map = [];
        foreach ($rows as $row) {
            $atdId = (int) $row->activity_type_detail;
            $roleId = (int) $row->role;
            if ($atdId < 1 || $roleId < 1) {
                continue;
            }
            $map[$atdId][$roleId] = true;
        }

        return $map;
    }

    /**
     * @param  list<array{id: int, columns: list<array{key: string, role_id: int, index: int, style_column: string}>}>  $programs
     * @param  array<int, Collection<int, object>>  $rolesByProgram
     * @return array{byRoleIndex: array<string, string>, roles: array<int, object>}
     */
    private function indexColumnsByRole(array $programs, array $rolesByProgram): array
    {
        $byRoleIndex = [];
        $roles = [];

        foreach ($rolesByProgram as $programRoles) {
            foreach ($programRoles as $role) {
                $roles[(int) $role->id] = $role;
            }
        }

        foreach ($programs as $program) {
            foreach ($program['columns'] as $col) {
                if (! isset($col['role_id'])) {
                    continue;
                }
                $byRoleIndex[$col['role_id'].':'.$col['index']] = $col['key'];
            }
        }

        return ['byRoleIndex' => $byRoleIndex, 'roles' => $roles];
    }

    /**
     * @param  Collection<int, object>  $activities
     * @param  array{byRoleIndex: array<string, string>, roles: array<int, object>}  $columnIndex
     * @param  array<int, Collection<int, object>>  $rolesByProgram
     * @param  array<int, array<int, true>>  $visibleRolesByAtd
     * @param  array<int, array<int, string>>  $teamNames
     * @return list<array{column_key: string, start: Carbon, end: Carbon, text: string, rowspan: int, style_column: string, team_no?: int, team_tooltip?: string}>
     */
    private function placeActivities(
        Collection $activities,
        array $columnIndex,
        array $rolesByProgram,
        array $visibleRolesByAtd,
        array $teamNames,
    ): array {
        $placed = [];
        $byRoleIndex = $columnIndex['byRoleIndex'];

        foreach ($activities as $a) {
            $programId = (int) ($a->activity_first_program_id ?? 0);
            if ($programId < 1 || ! isset($rolesByProgram[$programId])) {
                continue;
            }

            $text = trim((string) ($a->activity_name ?? ''));
            if ($text === '') {
                $text = '—';
            }

            $start = Carbon::parse($a->start_time);
            $end = Carbon::parse($a->end_time);
            $duration = max(self::SLOT_MINUTES, (int) $start->diffInMinutes($end));
            $rowspan = max(1, (int) ceil($duration / self::SLOT_MINUTES));
            // Snap display start to 5-minute grid floor
            $gridStart = $start->copy()->minute((int) (floor($start->minute / self::SLOT_MINUTES) * self::SLOT_MINUTES))->second(0);
            $activityId = (int) ($a->activity_id ?? 0);
            $atdId = (int) ($a->activity_type_detail_id ?? 0);
            $visibleRoles = $visibleRolesByAtd[$atdId] ?? [];

            $programRoles = $rolesByProgram[$programId];
            $styleColumn = OverviewPlanStyle::ownActivityColumn($a->group_overview_plan_column ?? null)
                ?? $this->styleColumnForProgram($programId);
            $tableStyle = OverviewPlanStyle::fieldOverviewColumn($programId);

            $lane = (int) ($a->lane ?? 0);
            if ($lane > 0) {
                foreach ($programRoles as $role) {
                    if ($role->differentiation_parameter !== 'lane') {
                        continue;
                    }
                    if (! isset($visibleRoles[(int) $role->id])) {
                        continue;
                    }
                    $key = $byRoleIndex[$role->id.':'.$lane] ?? null;
                    if ($key === null) {
                        continue;
                    }
                    $placed[] = $this->withTeamLabels([
                        'column_key' => $key,
                        'start' => $gridStart->copy(),
                        'end' => $end->copy(),
                        'text' => $text,
                        'rowspan' => $rowspan,
                        'style_column' => $styleColumn,
                        'activity_id' => $activityId,
                    ], $programId, [(int) ($a->team ?? 0)], $teamNames);
                }
            }

            foreach ([1, 2] as $ti) {
                $tableNo = (int) ($a->{'table_'.$ti} ?? 0);
                if ($tableNo < 1) {
                    continue;
                }

                foreach ($programRoles as $role) {
                    if ($role->differentiation_parameter !== 'table') {
                        continue;
                    }
                    if (! isset($visibleRoles[(int) $role->id])) {
                        continue;
                    }
                    $key = $byRoleIndex[$role->id.':'.$tableNo] ?? null;
                    if ($key === null) {
                        continue;
                    }
                    $placed[] = $this->withTeamLabels([
                        'column_key' => $key,
                        'start' => $gridStart->copy(),
                        'end' => $end->copy(),
                        'text' => $text,
                        'rowspan' => $rowspan,
                        'style_column' => $tableStyle,
                        'activity_id' => $activityId,
                    ], $programId, [(int) ($a->{'table_'.$ti.'_team'} ?? 0)], $teamNames);
                }
            }

            $pairIndex = RoleDifferentiation::tablePairIndex(
                (int) ($a->table_1 ?? 0),
                (int) ($a->table_2 ?? 0),
            );
            if ($pairIndex !== null) {
                foreach ($programRoles as $role) {
                    if ($role->differentiation_parameter !== 'table_pair') {
                        continue;
                    }
                    if (! isset($visibleRoles[(int) $role->id])) {
                        continue;
                    }
                    $key = $byRoleIndex[$role->id.':'.$pairIndex] ?? null;
                    if ($key === null) {
                        continue;
                    }
                    $placed[] = $this->withTeamLabels([
                        'column_key' => $key,
                        'start' => $gridStart->copy(),
                        'end' => $end->copy(),
                        'text' => $text,
                        'rowspan' => $rowspan,
                        'style_column' => $tableStyle,
                        'activity_id' => $activityId,
                    ], $programId, [
                        (int) ($a->table_1_team ?? 0),
                        (int) ($a->table_2_team ?? 0),
                    ], $teamNames);
                }
            }
        }

        return $placed;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  list<int>  $teamNos
     * @param  array<int, array<int, string>>  $teamNames
     * @return array<string, mixed>
     */
    private function withTeamLabels(array $event, int $programId, array $teamNos, array $teamNames): array
    {
        $labels = [];
        foreach ($teamNos as $teamNo) {
            $no = (int) $teamNo;
            $tooltip = PreviewTeamLabels::tooltipFor($programId, $no, $teamNames);
            if ($tooltip === null) {
                continue;
            }
            $labels[] = [
                'no' => $no,
                'tooltip' => $tooltip,
            ];
        }
        if ($labels !== []) {
            $event['team_labels'] = $labels;
        }

        return $event;
    }

    /**
     * @param  list<array{column_key: string, start: Carbon, end: Carbon, text: string, rowspan: int, style_column: string}>  $placed
     * @return array<string, array{date: Carbon, timeSlots: list<Carbon>, events: list<array{column_key: string, start: Carbon, end: Carbon, text: string, rowspan: int, style_column: string}>}>
     */
    private function bucketByDay(array $placed): array
    {
        $byDay = [];

        foreach ($placed as $event) {
            $dayKey = $event['start']->format('Y-m-d');
            if (! isset($byDay[$dayKey])) {
                $byDay[$dayKey] = [
                    'date' => $event['start']->copy()->startOfDay(),
                    'events' => [],
                ];
            }
            $byDay[$dayKey]['events'][] = $event;
        }

        ksort($byDay);

        foreach ($byDay as $dayKey => &$day) {
            $events = collect($day['events']);
            $earliest = $events->min('start');
            $latest = $events->max('end');

            $startHour = $earliest->hour;
            $endHour = $latest->hour;
            $endMinute = 55; // complete last hour on 5-min grid (12 rows)
            $dayStart = Carbon::createFromTime($startHour, 0, 0);
            $dayEnd = Carbon::createFromTime($endHour, $endMinute, 0);

            $slots = [];
            $current = $dayStart->copy();
            while ($current->lte($dayEnd)) {
                $slots[] = $current->copy();
                $current->addMinutes(self::SLOT_MINUTES);
            }
            $day['timeSlots'] = $slots;
        }
        unset($day);

        return $byDay;
    }
}
