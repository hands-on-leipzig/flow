<?php

declare(strict_types=1);

namespace App\Print;

use App\Enums\FirstProgram;
use App\Models\Event;
use App\Services\EventTitleService;
use App\Support\StaffingAssignmentLabel;
use Illuminate\Support\Facades\DB;

/**
 * Who sits in which jury group, at which table or mat, in which expert group.
 * One page per program and kind (jury, referees, experts), one column per group.
 */
final class StaffingListAssembler
{
    /** m_role id => kind */
    private const KINDS = [
        4 => 'Jury', 22 => 'Jury',
        5 => 'Schiedsrichter:innen', 23 => 'Schiedsrichter:innen',
        9 => 'Gutachter:innen',
    ];

    /**
     * The responsible roles of each page's role: no link in the database, they belong together by program and kind.
     * Explore has a second lead for the afternoon, but only with two groups.
     */
    private const LEADERS = [
        4 => [27], 22 => [29],
        5 => [28], 23 => [30],
        9 => [32, 38],
    ];

    public function __construct(private EventTitleService $titles) {}

    /**
     * @return array{
     *     title_short: string,
     *     title_long: string,
     *     pages: list<array{title: string, leaders: list<array{label: string, names: list<string>}>, columns: list<array{head: string, names: list<string>}>}>
     * }
     */
    public function assemble(Event $event): array
    {
        $maps = StaffingAssignmentLabel::placeMapsForEvent((int) $event->id);
        $planId = (int) (DB::table('plan')->where('event', $event->id)->value('id') ?? 0);
        $exploreGroups = $planId > 0 ? ExploreGroups::forPlan($planId) : null;

        $roles = DB::table('event_staffing_role as r')
            ->join('m_role as mr', 'mr.id', '=', 'r.m_role')
            ->join('m_first_program as fp', 'fp.id', '=', 'mr.first_program')
            ->where('r.event', $event->id)
            ->whereIn('r.m_role', array_keys(self::KINDS))
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->orderBy('mr.sequence')
            ->get(['r.id', 'r.m_role', 'r.label', 'r.group_label', 'mr.name as catalog_name', 'mr.first_program', 'fp.name as program_name', 'fp.display_name as program_display']);

        $pages = [];
        foreach ($roles as $role) {
            $roleLabel = trim((string) ($role->label ?: $role->catalog_name));
            $groupLabel = trim((string) ($role->group_label ?? '')) !== '' ? (string) $role->group_label : null;

            $groups = DB::table('event_staffing_group')
                ->where('event_staffing_role', $role->id)
                ->orderBy('group_index')
                ->get(['id', 'group_index', 'surplus']);

            $columns = [];
            $total = 0;
            foreach ($groups as $group) {
                $names = $this->names((int) $event->id, (int) $group->id);
                if ((bool) $group->surplus && $names === []) {
                    continue;
                }
                $index = (int) $group->group_index;
                $place = StaffingAssignmentLabel::placeLabelForGroup($groupLabel, $roleLabel, (int) $role->first_program, $index, $maps);
                $head = StaffingAssignmentLabel::containerTitle($groupLabel, $index, $roleLabel, $place);
                // Two Explore groups: the judge groups are counted over both, the first ones work in the morning
                $half = (int) $role->first_program === FirstProgram::EXPLORE->value ? $exploreGroups?->ofLane($index) : null;
                if ($half !== null) {
                    $head .= ' ('.ExploreGroups::label($half).')';
                }
                $columns[] = [
                    'head' => $head,
                    'names' => $names,
                ];
                $total += count($names);
            }
            if ($total === 0) {
                continue;
            }
            $pages[] = [
                'leaders' => $this->leaders((int) $event->id, self::LEADERS[(int) $role->m_role], $exploreGroups),
                'title' => (trim((string) ($role->program_display ?? '')) !== '' ? trim((string) $role->program_display) : (string) $role->program_name).' – '.self::KINDS[(int) $role->m_role],
                'columns' => $columns,
            ];
        }

        $programs = DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $event->id)
            ->orderBy('fp.sequence')
            ->pluck('fp.name')
            ->map(fn ($name) => (object) ['name' => $name])
            ->all();
        $titles = $this->titles->titles((object) [
            'name' => $event->name ?? '',
            'level' => $event->level ?? 0,
            'programs' => $programs,
        ]);

        return ['title_short' => $titles['title_short'], 'title_long' => $titles['title_long'], 'pages' => $pages];
    }

    /**
     * People of one group who did not call off, by last name.
     *
     * @return list<string>
     */
    private function names(int $eventId, int $groupId): array
    {
        $rows = DB::table('event_staffing_assignment as a')
            ->join('volunteer_person as p', 'p.id', '=', 'a.volunteer_person')
            ->leftJoin('event_volunteer_roster as vr', function ($j) use ($eventId) {
                $j->on('vr.volunteer_person', '=', 'a.volunteer_person')->where('vr.event', '=', $eventId);
            })
            ->where('a.event_staffing_group', $groupId)
            ->whereNull('vr.cancelled_at')
            ->get(['p.first_name', 'p.last_name'])
            ->map(fn ($p) => ['last' => trim((string) $p->last_name), 'first' => trim((string) $p->first_name)])
            ->all();
        usort($rows, fn (array $a, array $b) => strcoll(mb_strtolower($a['last'].' '.$a['first']), mb_strtolower($b['last'].' '.$b['first'])));

        return array_map(fn (array $r) => trim($r['first'].' '.$r['last']), $rows);
    }

    /**
     * The people of each responsible role, without those who called off. A role that is not there is left out,
     * except the first one: without it the page says "noch nicht besetzt".
     *
     * @param  list<int>  $mRoles
     * @return list<array{label: string, names: list<string>}>
     */
    private function leaders(int $eventId, array $mRoles, ?ExploreGroups $exploreGroups): array
    {
        $leaders = [];
        foreach ($mRoles as $position => $mRole) {
            $role = DB::table('event_staffing_role')->where('event', $eventId)->where('m_role', $mRole)->first(['id', 'label', 'surplus']);
            if ($position > 0 && (! $role || $role->surplus)) {
                continue;
            }
            $label = trim((string) ($role->label ?? '')) !== ''
                ? trim((string) $role->label)
                : (string) (DB::table('m_role')->where('id', $mRole)->value('name') ?? 'Verantwortliche');
            // Two Explore groups: the first lead works in the morning, the second one in the afternoon
            if ($position === 0 && $mRole === 32 && $exploreGroups?->active() && ! str_contains($label, 'Vormittag')) {
                $label .= ' ('.ExploreGroups::label(ExploreGroups::MORNING).')';
            }
            $leaders[] = ['label' => $label, 'names' => $role ? $this->leaderNames($eventId, (int) $role->id) : []];
        }

        return $leaders;
    }

    /**
     * @return list<string>
     */
    private function leaderNames(int $eventId, int $roleId): array
    {
        $rows = DB::table('event_staffing_assignment as a')
            ->join('volunteer_person as p', 'p.id', '=', 'a.volunteer_person')
            ->leftJoin('event_volunteer_roster as vr', function ($j) use ($eventId) {
                $j->on('vr.volunteer_person', '=', 'a.volunteer_person')->where('vr.event', '=', $eventId);
            })
            ->where('a.event_staffing_role', $roleId)
            ->whereNull('vr.cancelled_at')
            ->get(['p.first_name', 'p.last_name'])
            ->map(fn ($p) => ['last' => trim((string) $p->last_name), 'first' => trim((string) $p->first_name)])
            ->all();
        usort($rows, fn (array $a, array $b) => strcoll(mb_strtolower($a['last'].' '.$a['first']), mb_strtolower($b['last'].' '.$b['first'])));

        return array_map(fn (array $r) => trim($r['first'].' '.$r['last']), $rows);
    }
}
