<?php

// app/Services/ActivityFetcherService.php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\PlanParameter;
use App\Support\TableFieldLabels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ActivityFetcherService
{
    public function __construct(private readonly VolunteerTeams $volunteers = new VolunteerTeams) {}

    /**
     * Zentrale Activity-Query mit optionalen Joins/Filtern.
     *
     * @param  list<int>  $roles
     * @param  list<int>  $rooms
     * @param  list<string>  $alsoAtdCodes  Extra ATD codes included even when not visible to $roles.
     */
    public function fetchActivities(
        int $plan,
        array $roles = [],
        bool $includeRooms = false,
        bool $includeGroupMeta = false,
        bool $includeActivityMeta = false,
        bool $includeTeamNames = false,
        bool $freeBlocks = true,
        bool $include_past = false,
        array $rooms = [], // optionaler Filter: nur Aktivitäten in diesen Räumen (IDs), empty = alle Räume
        array $alsoAtdCodes = [],
    ) {

        $q = DB::table('activity as a')
            ->join('activity_group as ag', 'a.activity_group', '=', 'ag.id')
            ->join('m_activity_type_detail as atd', 'a.activity_type_detail', '=', 'atd.id')
            ->leftJoin('m_first_program as fp', 'atd.first_program', '=', 'fp.id')
            ->leftJoin('extra_block as peb', 'a.extra_block', '=', 'peb.id')
            ->join('plan as p', 'p.id', '=', 'ag.plan')
            ->join('event as e', 'e.id', '=', 'p.event')
            ->leftJoin('team_plan as tp_slot', function ($j) {
                $j->on('tp_slot.plan', '=', 'p.id')
                    ->on('tp_slot.team_number_plan', '=', 'a.slot_team');
            })
            ->leftJoin('team as t_slot', function ($j) {
                $j->on('t_slot.id', '=', 'tp_slot.team')
                    ->on('t_slot.event', '=', 'p.event');
            })
            ->where('ag.plan', $plan);

        // Rollen-Filter (optional). alsoAtdCodes is OR-ed in so Überblick can
        // include coaches briefings without adding Team to the role list.
        if (! empty($roles)) {
            $q->where(function ($w) use ($roles, $alsoAtdCodes) {
                $w->whereIn('atd.id', function ($sub) use ($roles) {
                    $sub->select('activity_type_detail')
                        ->from('m_visibility')
                        ->whereIn('role', $roles);
                });
                if ($alsoAtdCodes !== []) {
                    $w->orWhereIn('atd.code', $alsoAtdCodes);
                }
            });
        }

        // Free-Blocks filtern (optional)
        if (! $freeBlocks) {
            $q->where(function ($sub) {
                $sub->whereNull('a.extra_block')
                    ->orWhere('peb.type', '<>', 'free');
            });
        }

        // Filter: exclude activities outside event date range (default)
        if (! $include_past) {
            // Lower bound: activities must start on or after event start date
            $q->whereColumn('a.start', '>=', 'e.date');

            // Upper bound: activities must start on or before event end date
            // Event end date = e.date + (e.days - 1) days
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                $q->whereRaw(
                    "date(a.start) <= date(e.date, '+' || (COALESCE(e.days, 1) - 1) || ' days')"
                );
            } else {
                $q->whereRaw(
                    'DATE(a.start) <= DATE(e.date) + INTERVAL (COALESCE(e.days, 1) - 1) DAY'
                );
            }
        }

        // Group-Meta (optional)
        if ($includeGroupMeta) {
            $q->leftJoin('m_activity_type_detail as ag_atd', 'ag_atd.id', '=', 'ag.activity_type_detail')
                ->leftJoin('m_first_program as ag_fp', 'ag_fp.id', '=', 'ag_atd.first_program')
                ->leftJoin('m_activity_type as ag_at', 'ag_at.id', '=', 'ag_atd.activity_type');
        }

        // Rooms (optional)
        if ($includeRooms || ! empty($rooms)) {
            $q->leftJoin('m_room_type as rt_room', 'a.room_type', '=', 'rt_room.id')
                ->leftJoin('room_type_room as rtr', function ($j) {
                    $j->on('rtr.room_type', '=', 'a.room_type')
                        ->on('rtr.event', '=', 'p.event');
                })
                ->leftJoin('room as r', function ($j) {
                    // (r.id = rtr.room AND r.event = p.event) OR (r.id = peb.room AND r.event = p.event)
                    $j->on('r.id', '=', 'rtr.room')
                        ->on('r.event', '=', 'p.event')
                        ->orOn(function ($or) {
                            $or->on('r.id', '=', 'peb.room')
                                ->on('r.event', '=', 'p.event');
                        });
                });

            if (! empty($rooms)) {
                $q->where(function ($sub) use ($rooms) {
                    $sub->whereIn('r.id', $rooms);
                });
            }
        }

        // Team-Namen (optional): team_plan → team
        if ($includeTeamNames) {
            // Jury-Team
            $q->leftJoin('team_plan as tp_j', function ($j) {
                $j->on('tp_j.plan', '=', 'p.id')
                    ->on('tp_j.team_number_plan', '=', 'a.jury_team')
                    ->whereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('team as tx')
                            ->whereColumn('tx.id', 'tp_j.team')
                            ->whereColumn('tx.event', 'p.event')
                            ->whereColumn('tx.first_program', 'atd.first_program');
                    });
            })->leftJoin('team as t_j', function ($j) {
                $j->on('t_j.id', '=', 'tp_j.team')
                    ->on('t_j.event', '=', 'p.event')
                    ->on('t_j.first_program', '=', 'atd.first_program');
            });

            // Table 1
            $q->leftJoin('team_plan as tp_t1', function ($j) {
                $j->on('tp_t1.plan', '=', 'p.id')
                    ->on('tp_t1.team_number_plan', '=', 'a.table_1_team')
                    ->whereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('team as tx1')
                            ->whereColumn('tx1.id', 'tp_t1.team')
                            ->whereColumn('tx1.event', 'p.event')
                            ->whereColumn('tx1.first_program', 'atd.first_program');
                    });
            })->leftJoin('team as t_t1', function ($j) {
                $j->on('t_t1.id', '=', 'tp_t1.team')
                    ->on('t_t1.event', '=', 'p.event')
                    ->on('t_t1.first_program', '=', 'atd.first_program');
            });

            // Table 2
            $q->leftJoin('team_plan as tp_t2', function ($j) {
                $j->on('tp_t2.plan', '=', 'p.id')
                    ->on('tp_t2.team_number_plan', '=', 'a.table_2_team')
                    ->whereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('team as tx2')
                            ->whereColumn('tx2.id', 'tp_t2.team')
                            ->whereColumn('tx2.event', 'p.event')
                            ->whereColumn('tx2.first_program', 'atd.first_program');
                    });
            })->leftJoin('team as t_t2', function ($j) {
                $j->on('t_t2.id', '=', 'tp_t2.team')
                    ->on('t_t2.event', '=', 'p.event')
                    ->on('t_t2.first_program', '=', 'atd.first_program');
            });
        }

        // Table-Names (Override aus table_event, scoped by program)
        // Join on the actual number: rotated rounds and catalog plans put any table on either side.
        $q->leftJoin('table_event as te1', function ($j) {
            $j->on('te1.event', '=', 'p.event')
                ->on('te1.first_program', '=', 'atd.first_program')
                ->on('te1.table_number', '=', 'a.table_1');
        });
        $q->leftJoin('table_event as te2', function ($j) {
            $j->on('te2.event', '=', 'p.event')
                ->on('te2.first_program', '=', 'atd.first_program')
                ->on('te2.table_number', '=', 'a.table_2');
        });

        // Basisselektion
        $select = '
            a.id as activity_id,
            ag.id as activity_group_id,
            ag.plan as plan_id,
            a.start as start_time,
            a.`end` as end_time,
            COALESCE(peb.name, atd.name_preview) as activity_name,
            atd.id as activity_type_detail_id,
            atd.first_program as table_label_first_program,
            fp.name as program_name,
            a.jury_lane as lane,
            a.jury_team as team,
            a.table_1 as table_1,
            a.table_1_team as table_1_team,
            a.table_2 as table_2,
            a.table_2_team as table_2_team,
            a.extra_block as extra_block_id,
            peb.type as extra_block_type,
            NULLIF(TRIM(te1.table_name), "") AS table_1_name,
            NULLIF(TRIM(te2.table_name), "") AS table_2_name,
            a.slot_team as slot_team
        ';

        if ($includeRooms) {
            $select .= ',
                p.event as event_id,
                a.room_type as room_type_id,
                rt_room.name as room_type_name,
                rt_room.sequence as room_type_sequence,
                r.id as room_id,
                r.name as room_name,
                r.navigation_instruction as room_navigation,
                r.sequence as room_sequence,
                r.is_accessible as room_is_accessible
            ';
        }

        // --- Activity-Meta: bei Extra-Block Name/Description aus peb.* ziehen
        if ($includeActivityMeta) {
            $select .= ',
            CASE 
                WHEN a.extra_block IS NOT NULL THEN COALESCE(peb.name, atd.name)
                ELSE atd.name
            END                        as activity_atd_name,
                atd.code                   as activity_type_code,
                atd.presence               as activity_presence,
                atd.first_program          as activity_first_program_id,
                fp.name                    as activity_first_program_name,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN COALESCE(peb.description, atd.description)
                    ELSE atd.description
                END                        as activity_description,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN COALESCE(NULLIF(TRIM(peb.link), ""), atd.link)
                    ELSE atd.link
                END                        as activity_link
            ';
        }

        // --- Group-Meta: ebenfalls bei Extra-Block Name/Description aus peb.* (auch wenn es formal Group-Meta ist)
        if ($includeGroupMeta) {
            $select .= ',
                ag.activity_type_detail    as activity_type_group,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN COALESCE(peb.name, ag_atd.name)
                    ELSE ag_atd.name
                END                        as group_atd_name,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN peb.first_program
                    ELSE ag_atd.first_program
                END                        as group_first_program_id,
                ag_fp.name                 as group_first_program_name,
                ag_fp.logo_stem            as group_logo_stem,
                ag_fp.display_name         as group_first_program_display_name,
                ag_fp.official_name        as group_first_program_official_name,
                ag_at.overview_plan_column as group_overview_plan_column,
                ag_at.id                   as activity_type_id,
                ag_at.name                 as activity_type_name,
                ag_atd.code                as group_activity_type_code,
                ag_atd.presence            as group_presence,
                a.extra_block as is_extra_block,
                ag.activity_type_detail as activity_type_detail,
                ag.explore_group           as group_explore_group,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN COALESCE(peb.description, ag_atd.description)
                    ELSE ag_atd.description
                END                        as group_description,
                CASE 
                    WHEN a.extra_block IS NOT NULL THEN COALESCE(NULLIF(TRIM(peb.link), ""), ag_atd.link)
                    ELSE ag_atd.link
                END                        as group_link
            ';
        }

        if ($includeTeamNames) {
            $select .= ',
                t_j.id    as jury_team_id,
                t_j.name  as jury_team_name,
                t_j.team_number_hot  as jury_team_number_hot,
                COALESCE(tp_j.noshow, false) as jury_team_noshow,
                t_t1.id   as table_1_team_id,
                t_t1.name as table_1_team_name,
                t_t1.team_number_hot as table_1_team_number_hot,
                COALESCE(tp_t1.noshow, false) as table_1_team_noshow,
                t_t2.id   as table_2_team_id,
                t_t2.name as table_2_team_name,
                t_t2.team_number_hot as table_2_team_number_hot,
                COALESCE(tp_t2.noshow, false) as table_2_team_noshow
            ';
        }

        // The empty place of a match: the database keeps 0 there, only released volunteers are filled in below.
        $volunteersPublic = $this->volunteers->isPublic($plan);
        if ($volunteersPublic) {
            $select .= ', a.volunteer_team as volunteer_team, p.event as volunteer_event_id';
        }

        // vor dem finalen orderBy einbauen:
        $q->leftJoinSub(
            DB::table('activity')
                ->select('activity_group', DB::raw('MIN(start) as group_first_start'))
                ->groupBy('activity_group'),
            'ag_min',
            'ag_min.activity_group',
            '=',
            'ag.id'
        );

        // sortieren: erst Gruppenstart, dann Activity-Start
        $q->orderBy('ag_min.group_first_start')
            ->orderBy('a.start');

        $countsByProgram = $this->tableCountsForPlan($plan);
        $rows = $q->selectRaw($select)->get();

        foreach ($rows as $row) {
            $fp = (int) ($row->activity_first_program_id ?? $row->table_label_first_program ?? 0);
            $count = $countsByProgram[$fp] ?? 0;
            $n1 = (int) ($row->table_1 ?? 0);
            $row->table_1_name = $n1 >= 1
                ? TableFieldLabels::effective($fp, $n1, $row->table_1_name ?? null, $count)
                : null;
            $n2 = (int) ($row->table_2 ?? 0);
            $row->table_2_name = $n2 >= 1
                ? TableFieldLabels::effective($fp, $n2, $row->table_2_name ?? null, $count)
                : null;
            $row->table_1_volunteer = false;
            $row->table_2_volunteer = false;
        }

        if ($volunteersPublic) {
            $this->fillInVolunteers($plan, $rows, $includeTeamNames);
        }

        return $rows;
    }

    /**
     * Put the volunteer team where the match has no team. table_x_volunteer marks it, and the name says so too,
     * so an output that ignores the mark still does not show the match as a scored one.
     *
     * @param  Collection<int, object>  $rows
     */
    private function fillInVolunteers(int $plan, Collection $rows, bool $includeTeamNames): void
    {
        $teams = [];
        foreach ($rows as $row) {
            $number = (int) $row->volunteer_team;
            $event = $row->volunteer_event_id;
            unset($row->volunteer_team, $row->volunteer_event_id);
            $side = (int) $row->table_1_team === 0 ? 1 : ((int) $row->table_2_team === 0 ? 2 : null);
            if ($number < 1 || $side === null) {
                continue;
            }

            $row->{"table_{$side}_team"} = $number;
            $row->{"table_{$side}_volunteer"} = true;
            if (! $includeTeamNames) {
                continue;
            }
            $program = (int) $row->table_label_first_program;
            $teams[$program] ??= DB::table('team_plan')
                ->join('team', 'team.id', '=', 'team_plan.team')
                ->where('team_plan.plan', $plan)
                ->where('team.event', $event)
                ->where('team.first_program', $program)
                ->get(['team_plan.team_number_plan', 'team_plan.noshow', 'team.id', 'team.name', 'team.team_number_hot'])
                ->keyBy(fn ($team) => (int) $team->team_number_plan);
            $team = $teams[$program]->get($number);
            $name = trim((string) ($team->name ?? '')) ?: sprintf('T%02d', $number);
            $row->{"table_{$side}_team_id"} = $team->id ?? null;
            $row->{"table_{$side}_team_name"} = $name.VolunteerTeams::SUFFIX;
            $row->{"table_{$side}_team_number_hot"} = $team->team_number_hot ?? null;
            $row->{"table_{$side}_team_noshow"} = (int) ($team->noshow ?? 0);
        }
    }

    /**
     * @return array<int, int>
     */
    private function tableCountsForPlan(int $planId): array
    {
        try {
            $params = PlanParameter::load($planId);
        } catch (\Throwable) {
            return [];
        }

        $counts = [];
        foreach ([FirstProgram::CHALLENGE->value, FirstProgram::FUTURE_8->value] as $fp) {
            $counts[$fp] = max(0, (int) $params->get(TableFieldLabels::countParamName($fp), 0));
        }

        return $counts;
    }
}
