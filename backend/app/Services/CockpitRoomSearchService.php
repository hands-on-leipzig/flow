<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Models\CheckIn;
use App\Models\Event;
use App\Print\ExploreGroups;
use App\Support\EventDayClock;
use App\Support\RoleScheduleSlice;
use App\Support\StaffingAssignmentLabel;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cockpit search by room: who the plan puts into a room now, later or earlier that day.
 *
 * Room -> activities -> roles (m_visibility, with lane or table) -> people. Local roles
 * have no activities, so they cannot be found here.
 */
class CockpitRoomSearchService
{
    private const SECTIONS = ['now' => 'Jetzt hier', 'later' => 'Später hier', 'earlier' => 'War hier'];

    public function __construct(
        private ActivityFetcherService $activities,
        private PublicPlanService $publicPlan,
        private CheckInService $checkIn,
        private NoShowService $noShows,
    ) {}

    /**
     * @return list<array{id: int, name: string, sections: list<array{key: string, label: string, entries: list<array<string, mixed>>}>}>
     */
    public function search(Event $event, string $query, ?Carbon $pivot = null): array
    {
        $rooms = $this->matchingRooms((int) $event->id, $query);
        if ($rooms->isEmpty()) {
            return [];
        }

        $pivot ??= EventDayClock::live(
            $event->date ? Carbon::parse($event->date)->format('Y-m-d') : null,
            max(1, (int) ($event->days ?? 1)),
        );
        $planId = (int) DB::table('plan')->where('event', $event->id)->orderBy('id')->value('id');
        $records = $this->noShows->records($event);
        $teams = $planId > 0 ? $this->teams($planId) : collect();
        $byRoom = $planId > 0 ? $this->stays($event, $planId, $rooms->pluck('id')->all(), $teams, $pivot) : [];

        return $rooms->map(function (object $room) use ($byRoom, $teams, $records) {
            $sections = $byRoom[(int) $room->id] ?? [];
            $area = $teams->where('room', $room->id)->sortBy('name')->values();
            if ($area->isNotEmpty()) {
                $sections[] = [
                    'key' => 'area',
                    'label' => 'Teambereich',
                    'entries' => $area->map(fn (object $team) => $this->teamEntry($team))->all(),
                ];
            }
            foreach ($sections as &$section) {
                foreach ($section['entries'] as &$entry) {
                    $record = $entry['subject_id'] === null
                        ? null
                        : $records->get($entry['subject_type'].':'.$entry['subject_id']);
                    $status = $this->checkIn->recordStatusPayload($record);
                    $entry['status'] = $status['status'];
                    $entry['no_show_reason'] = $status['no_show_reason'];
                    $entry['no_show_source'] = $status['no_show_source'];
                }
            }

            return ['id' => (int) $room->id, 'name' => (string) $room->name, 'sections' => $sections];
        })->values()->all();
    }

    /** "A.13", "a 13" and "A13" are the same room. */
    private static function normalize(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /** @return Collection<int, object> Exact name first, then in the order of the room list. */
    private function matchingRooms(int $eventId, string $query): Collection
    {
        $needle = self::normalize($query);
        if (mb_strlen($needle) < 2) {
            return collect();
        }

        return DB::table('room')
            ->where('event', $eventId)
            ->orderBy('sequence')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->filter(fn (object $room) => str_contains(self::normalize((string) $room->name), $needle))
            ->sortBy(fn (object $room) => self::normalize((string) $room->name) === $needle ? 0 : 1)
            ->values();
    }

    /**
     * @param  list<int>  $roomIds
     * @param  Collection<int, object>  $teams
     * @return array<int, list<array{key: string, label: string, entries: list<array<string, mixed>>}>>
     */
    private function stays(Event $event, int $planId, array $roomIds, Collection $teams, Carbon $pivot): array
    {
        $day = $pivot->format('Y-m-d');
        $rows = $this->activities->fetchActivities(
            $planId,
            includeRooms: true,
            includeGroupMeta: true,
            includeActivityMeta: true,
            rooms: $roomIds,
        )->filter(fn (object $row) => substr((string) $row->start_time, 0, 10) === $day);
        if ($rows->isEmpty()) {
            return [];
        }

        $visibleTo = [];
        foreach (DB::table('m_visibility')
            ->whereIn('activity_type_detail', $rows->pluck('activity_type_detail_id')->unique()->all())
            ->get(['activity_type_detail', 'role']) as $visibility) {
            $visibleTo[(int) $visibility->activity_type_detail][(int) $visibility->role] = true;
        }
        $slots = $this->roleSlots((int) $event->id, ExploreGroups::forPlan($planId));
        $params = $this->publicPlan->planParameters($planId);
        $exploreGroups = DB::table('activity')->whereIn('id', $rows->pluck('activity_id')->all())->pluck('explore_group', 'id');

        $at = $pivot->format('Y-m-d H:i');
        $found = [];
        foreach ($rows as $row) {
            $start = substr((string) $row->start_time, 0, 16);
            $end = substr((string) $row->end_time, 0, 16);
            $section = match (true) {
                $start > $at => 'later',
                $end > $at || $start === $at => 'now',
                default => 'earlier',
            };

            $entries = array_map(fn (object $team) => $this->teamEntry($team), $this->teamsOf($row, $teams));
            $roles = $visibleTo[(int) $row->activity_type_detail_id] ?? [];
            $forEveryone = $this->isForEveryone($row, $roles);
            foreach ($slots as $slot) {
                if (! isset($roles[$slot->m_role]) || ($forEveryone && $slot->differentiation !== null)) {
                    continue;
                }
                if (! $this->slotMatches($row, $slot, $params, $exploreGroups)) {
                    continue;
                }
                array_push($entries, ...$slot->entries);
            }

            foreach ($entries as $entry) {
                $this->remember($found[(int) $row->room_id], $section, $entry, [
                    'activity' => (string) $row->activity_atd_name,
                    'start' => substr($start, 11),
                    'end' => substr($end, 11),
                ]);
            }
        }

        return array_map(fn (array $people) => $this->sections($people), $found);
    }

    /**
     * Everyone is listed once, where they are easiest to reach: now, else the next time, else the last time.
     *
     * @param  array<string, array<string, mixed>>|null  $people
     */
    private function remember(?array &$people, string $section, array $entry, array $when): void
    {
        $people ??= [];
        $key = $entry['key'];
        $known = $people[$key] ?? null;
        $entry += $when + ['section' => $section];

        if ($known === null) {
            $people[$key] = $entry;

            return;
        }

        $rank = array_flip(array_keys(self::SECTIONS));
        $sameTime = $known['section'] === $section && $known['start'] === $entry['start'];
        if ($sameTime) {
            if ($entry['role'] !== null && ! in_array($entry['role'], explode(', ', (string) $known['role']), true)) {
                $people[$key]['role'] = $known['role'].', '.$entry['role'];
            }

            return;
        }
        $better = $known['section'] === $section
            ? ($section === 'earlier' ? $entry['start'] > $known['start'] : $entry['start'] < $known['start'])
            : $rank[$section] < $rank[$known['section']];
        if ($better) {
            $people[$key] = $entry;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $people
     * @return list<array{key: string, label: string, entries: list<array<string, mixed>>}>
     */
    private function sections(array $people): array
    {
        $sections = [];
        foreach (self::SECTIONS as $key => $label) {
            $entries = array_values(array_filter($people, fn (array $entry) => $entry['section'] === $key));
            if ($entries === []) {
                continue;
            }
            usort($entries, function (array $a, array $b) use ($key) {
                $byTime = $key === 'earlier' ? $b['start'] <=> $a['start'] : $a['start'] <=> $b['start'];

                return $byTime
                    ?: ($a['subject_type'] === CheckIn::SUBJECT_TEAM) <=> ($b['subject_type'] === CheckIn::SUBJECT_TEAM)
                    ?: ExploreGroups::compareText((string) $a['role'], (string) $b['role'])
                    ?: strcasecmp((string) $a['name'], (string) $b['name']);
            });
            $sections[] = ['key' => $key, 'label' => $label, 'entries' => $entries];
        }

        return $sections;
    }

    /**
     * Opening, lunch, stage and the like are visible to every role. Listing jury and referees there
     * would bring up everybody, so only roles without lane or table count.
     *
     * @param  array<int, true>  $roles
     */
    private function isForEveryone(object $row, array $roles): bool
    {
        if ($row->lane !== null || $row->table_1 !== null || $row->table_2 !== null) {
            return false;
        }
        foreach (FirstProgram::cases() as $program) {
            if (isset($roles[$program->audienceRoleId()])) {
                return true;
            }
        }

        return false;
    }

    private function slotMatches(object $row, object $slot, array $params, Collection $exploreGroups): bool
    {
        $index = $slot->group_index;
        if ($index === null) {
            return $slot->m_role !== ExploreGroups::JUDGE_LEAD_ROLE
                || $this->publicPlan->matchesExploreHalfDay($row, $slot->m_role, null, null, $params, $exploreGroups);
        }
        $lane = $slot->differentiation === 'lane' ? $index : null;
        $table = $slot->differentiation === 'table' ? $index : null;
        $tablePair = $slot->differentiation === 'table_pair' ? $index : null;

        return RoleScheduleSlice::matches($row, $lane, $table, null, fn () => true, $tablePair)
            && ($slot->m_role !== ExploreGroups::JUDGE_ROLE
                || $this->publicPlan->matchesExploreHalfDay($row, $slot->m_role, null, $lane, $params, $exploreGroups));
    }

    /**
     * Catalog roles of the event, one slot per group, each with its people or one "nicht besetzt" entry.
     *
     * @return list<object>
     */
    private function roleSlots(int $eventId, ExploreGroups $halfDays): array
    {
        $maps = StaffingAssignmentLabel::placeMapsForEvent($eventId);
        $rows = DB::table('event_staffing_role as r')
            ->join('m_role as mr', 'mr.id', '=', 'r.m_role')
            ->leftJoin('m_first_program as fp', 'fp.id', '=', 'mr.first_program')
            ->leftJoin('event_staffing_group as g', 'g.event_staffing_role', '=', 'r.id')
            ->where('r.event', $eventId)
            ->orderBy('r.sequence')
            ->orderBy('r.id')
            ->orderBy('g.group_index')
            ->get([
                'r.id', 'r.label', 'r.group_label', 'r.min', 'r.surplus', 'mr.id as m_role', 'mr.name as catalog_name',
                'mr.first_program', 'mr.differentiation_parameter as differentiation', 'fp.logo_stem',
                'g.id as group_id', 'g.group_index', 'g.surplus as group_surplus',
            ]);
        $people = DB::table('event_staffing_assignment as a')
            ->join('volunteer_person as p', 'p.id', '=', 'a.volunteer_person')
            ->whereIn('a.event_staffing_role', $rows->pluck('id')->unique()->all())
            ->orderBy('p.last_name')
            ->get(['a.event_staffing_role as role', 'a.event_staffing_group as group', 'p.id', 'p.first_name', 'p.last_name'])
            ->groupBy(fn (object $person) => $person->role.':'.$person->group);

        $slots = [];
        foreach ($rows as $row) {
            $programId = $row->first_program !== null ? (int) $row->first_program : null;
            $roleLabel = trim((string) ($row->label ?: $row->catalog_name));
            $index = $row->group_index !== null ? (int) $row->group_index : null;
            $groupLabel = $index !== null && $row->group_label ? (string) $row->group_label : null;
            $place = StaffingAssignmentLabel::placeLabelForGroup($groupLabel, $roleLabel, $programId, $index, $maps);
            $base = [
                'subject_type' => CheckIn::SUBJECT_VOLUNTEER,
                'role' => $halfDays->roleCaption(
                    StaffingAssignmentLabel::assignmentCaption($roleLabel, $groupLabel, $index, $place),
                    (int) $row->m_role,
                    $index,
                ),
                'logo_stem' => $row->logo_stem ?: null,
                'scope_kind' => $programId === null ? 'cross' : 'program',
            ];
            $assigned = $people->get($row->id.':'.$row->group_id, collect());
            $entries = $assigned->map(fn (object $person) => [
                'key' => 'volunteer:'.$person->id,
                'subject_id' => (int) $person->id,
                'name' => trim($person->first_name.' '.$person->last_name),
            ] + $base)->all();

            // Lane and table roles without groups are not needed in this plan.
            $needed = (int) ($row->min ?? 0) > 0 && ! $row->surplus && ! $row->group_surplus
                && ($row->differentiation === null || $row->group_id !== null);
            if ($entries === [] && $needed) {
                $entries = [['key' => 'vacant:'.$row->id.':'.$row->group_id, 'subject_id' => null, 'name' => null] + $base];
            }

            $slots[] = (object) [
                'm_role' => (int) $row->m_role,
                'differentiation' => $row->differentiation ?: null,
                'group_index' => $index,
                'entries' => array_values($entries),
            ];
        }

        // People without a group in a role that has groups: they belong to the role, the group is unknown.
        foreach ($rows->whereNotNull('group_id')->unique('id') as $row) {
            $loose = $people->get($row->id.':', collect());
            if ($loose->isEmpty()) {
                continue;
            }
            $programId = $row->first_program !== null ? (int) $row->first_program : null;
            $slots[] = (object) [
                'm_role' => (int) $row->m_role,
                'differentiation' => $row->differentiation ?: null,
                'group_index' => null,
                'entries' => $loose->map(fn (object $person) => [
                    'key' => 'volunteer:'.$person->id,
                    'subject_type' => CheckIn::SUBJECT_VOLUNTEER,
                    'subject_id' => (int) $person->id,
                    'name' => trim($person->first_name.' '.$person->last_name),
                    'role' => trim((string) ($row->label ?: $row->catalog_name)),
                    'logo_stem' => $row->logo_stem ?: null,
                    'scope_kind' => $programId === null ? 'cross' : 'program',
                ])->values()->all(),
            ];
        }

        return $slots;
    }

    /** @return Collection<int, object> */
    private function teams(int $planId): Collection
    {
        $halfDays = ExploreGroups::forPlan($planId);

        return DB::table('team_plan as tp')
            ->join('plan as p', 'p.id', '=', 'tp.plan')
            ->join('team as t', function ($join) {
                $join->on('t.id', '=', 'tp.team')->on('t.event', '=', 'p.event');
            })
            ->leftJoin('m_first_program as fp', 'fp.id', '=', 't.first_program')
            ->where('tp.plan', $planId)
            ->get(['t.id', 't.name', 't.first_program', 'tp.team_number_plan', 'tp.room', 'fp.logo_stem'])
            ->each(fn (object $team) => $team->explore_group = (int) $team->first_program === FirstProgram::EXPLORE->value
                ? $halfDays->ofTeam((int) $team->team_number_plan)
                : null);
    }

    /**
     * Plan numbers start at 1 in every program, so the program decides which team is meant.
     *
     * @param  Collection<int, object>  $teams
     * @return list<object>
     */
    private function teamsOf(object $row, Collection $teams): array
    {
        $numbers = array_filter([
            (int) $row->team, (int) $row->table_1_team, (int) $row->table_2_team, (int) $row->slot_team,
        ]);
        $programId = (int) ($row->activity_first_program_id ?? 0) ?: (int) ($row->group_first_program_id ?? 0);
        if ($numbers === [] || $programId === 0) {
            return [];
        }

        return $teams
            ->filter(fn (object $team) => (int) $team->first_program === $programId
                && in_array((int) $team->team_number_plan, $numbers, true))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function teamEntry(object $team): array
    {
        $name = trim((string) ($team->name ?? ''));

        return [
            'key' => 'team:'.$team->id,
            'subject_type' => CheckIn::SUBJECT_TEAM,
            'subject_id' => (int) $team->id,
            'name' => $name !== '' ? $name : 'Team '.$team->id,
            'role' => null,
            'logo_stem' => $team->logo_stem ?: null,
            'explore_group' => $team->explore_group,
            'scope_kind' => 'program',
        ];
    }
}
