<?php

declare(strict_types=1);

namespace App\Print;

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

    public function __construct(private EventTitleService $titles) {}

    /**
     * @return array{
     *     title_short: string,
     *     title_long: string,
     *     pages: list<array{title: string, columns: list<array{head: string, names: list<string>}>}>
     * }
     */
    public function assemble(Event $event): array
    {
        $maps = StaffingAssignmentLabel::placeMapsForEvent((int) $event->id);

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
                $columns[] = [
                    'head' => StaffingAssignmentLabel::containerTitle($groupLabel, $index, $roleLabel, $place),
                    'names' => $names,
                ];
                $total += count($names);
            }
            if ($total === 0) {
                continue;
            }
            $pages[] = [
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
}
