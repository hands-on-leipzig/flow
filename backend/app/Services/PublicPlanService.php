<?php

namespace App\Services;

use App\Enums\ExploreMode;
use App\Enums\FirstProgram;
use App\Models\Event;
use App\Models\Publication;
use App\Print\ExploreGroups;
use App\Support\EventDayClock;
use App\Support\PlanParameter;
use App\Support\ProgramCatalog;
use App\Support\ProgramPresence;
use App\Support\RoleDifferentiation;
use App\Support\RoleScheduleSlice;
use App\Support\StagePresentationBlock;
use App\Support\TableFieldLabels;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicPlanService
{
    private const LANE_MEETING_CODES = ['j_with_team', 'e_with_team', 'f8_j_with_team'];

    private const TABLE_MATCH_CODES = ['r_match', 'f8_r_match'];

    /** Shown at the empty place of a match while the volunteer team is not released. */
    public const EMPTY_PLACE_LABEL = 'Freiwilliges Team ohne Wertung';

    private const WITH_TEAM_CODES = ['e_with_team', 'j_with_team', 'f8_j_with_team', 'lc_with_team', 'f8_d1_with_team'];

    private const TABLE_SIDE_CODES = ['r_check', 'f8_r_alliance'];

    private const SLOT_BLOCK_CODES = ['e_slot_block', 'c_slot_block', 'f8_slot_block'];

    /** Morning robot-game groups: volunteer/unassigned sides stay off other teams’ sheets. */
    private const ROBOT_GAME_GROUP_CODES = [
        'r_test_round',
        'r_round_1',
        'r_round_2',
        'r_round_3',
        'f8_test_round',
        'f8_round_1',
        'f8_round_2',
        'f8_round_3',
        'f8_round_4',
        'f8_round_5',
    ];

    public function __construct(
        private AudienceSchedule $audience,
        private RoleFetcherService $roleFetcher,
        private EventTitleService $eventTitles,
        private VolunteerTeams $volunteers = new VolunteerTeams,
        private PracticeTables $practiceTables = new PracticeTables,
    ) {}

    /**
     * Role picker data.
     */
    public function getRoles(int $planId): array
    {
        $plan = DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->select(
                'plan.id as plan_id',
                'plan.event as event_id',
                'event.level as event_level',
                'event.name as event_name',
                'event.slug as event_slug',
                'event.check_in_enabled',
                'event.cockpit_enabled',
                'event.qrcode',
                'event.wifi_ssid',
                'event.wifi_qrcode',
                'event.wifi_password',
                'event.wifi_instruction',
                'event.link',
            )
            ->first();

        if (! $plan) {
            abort(404, 'Plan not found');
        }

        $teams = $this->teamsByPlanNumber($planId);
        $params = PlanParameter::load($planId);

        $byId = [];
        foreach ($this->roleFetcher->fetchRoles($planId) as $role) {
            if ((int) ($role->public_plan ?? 0) !== 1) {
                continue;
            }
            $byId[(int) $role->id] = $role;
        }
        foreach ($this->teamCatalogRoles($planId, $params) as $role) {
            $id = (int) $role->id;
            if (! isset($byId[$id])) {
                $byId[$id] = $role;
            }
        }

        $tableNames = $this->tableNamesForEvent((int) $plan->event_id);

        $roles = [];
        foreach ($this->sortPickerRoles($byId) as $role) {
            $roles[] = $this->serializePickerRole($role, $teams, $params, $tableNames);
        }

        $titles = $this->titlesForPlanRow($plan);

        return [
            'plan_id' => $planId,
            'event_id' => (int) $plan->event_id,
            'event_name' => $titles['title_long'],
            'slug' => $plan->event_slug ?: null,
            'publication_level' => Publication::levelOf((int) $plan->event_id),
            'check_in_enabled' => (bool) $plan->check_in_enabled,
            'cockpit_enabled' => (bool) $plan->cockpit_enabled,
            'programs' => $this->eventPrograms((int) $plan->event_id),
            'roles' => $roles,
            'practice_rooms' => $this->practiceRooms($planId),
            'qrcode' => self::storedPng($plan->qrcode ?? null),
            'wifi_qrcode' => self::wifiQrPng($plan),
            'public_link' => trim((string) ($plan->link ?? '')) !== '' ? trim((string) $plan->link) : null,
            'wifi' => (new Event)->forceFill([
                'wifi_ssid' => $plan->wifi_ssid,
                'wifi_password' => $plan->wifi_password,
                'wifi_instruction' => $plan->wifi_instruction,
                'wifi_qrcode' => $plan->wifi_qrcode,
            ])->guestWifi(),
            ...$titles,
        ];
    }

    /**
     * @param  array<int, object>  $byId
     * @return list<object>
     */
    private function sortPickerRoles(array $byId): array
    {
        $roles = array_values($byId);
        usort($roles, function (object $a, object $b): int {
            $aNull = $a->first_program === null ? 0 : 1;
            $bNull = $b->first_program === null ? 0 : 1;
            if ($aNull !== $bNull) {
                return $aNull <=> $bNull;
            }
            $bySeq = ((int) ($a->first_program_sequence ?? 0)) <=> ((int) ($b->first_program_sequence ?? 0));
            if ($bySeq !== 0) {
                return $bySeq;
            }

            return ((int) ($a->sequence ?? 0)) <=> ((int) ($b->sequence ?? 0));
        });

        return $roles;
    }

    /**
     * @return array{
     *     title_long: string,
     *     title_short: string,
     *     title_place: string
     * }
     */
    private function titlesForPlanRow(object $plan): array
    {
        $programs = DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', (int) $plan->event_id)
            ->get(['fp.name']);

        return $this->eventTitles->titles((object) [
            'name' => $plan->event_name,
            'level' => $plan->event_level,
            'programs' => $programs,
        ]);
    }

    /**
     * @param  array<int, array<int, string>>  $tableNames
     * @return array<string, mixed>
     */
    private function serializePickerRole(object $role, array $teams, PlanParameter $params, array $tableNames): array
    {
        $firstProgram = $role->first_program !== null ? (int) $role->first_program : null;
        $displayName = trim((string) ($role->first_program_display_name ?? ''));
        $officialName = $firstProgram === null
            ? null
            : ProgramCatalog::officialNameHtml(
                $firstProgram,
                $displayName !== '' ? $displayName : (string) ($role->first_program_name ?? '')
            );

        return [
            'id' => (int) $role->id,
            'name' => $role->name,
            'name_short' => $role->name_short,
            'first_program' => $firstProgram,
            'first_program_name' => $role->first_program_name,
            'first_program_sequence' => $role->first_program_sequence !== null
                ? (int) $role->first_program_sequence
                : null,
            'first_program_display_name' => $firstProgram === null
                ? null
                : ($displayName !== '' ? $displayName : ($role->first_program_name ?: null)),
            'first_program_official_name' => $firstProgram === null ? null : ($officialName !== '' ? $officialName : null),
            'color_hex' => $role->color_hex ?: '888888',
            'logo_stem' => $role->logo_stem,
            'logo_white' => $role->logo_white ?: 'FLL_column_heading.png',
            'differentiation_parameter' => $role->differentiation_parameter,
            'group_label' => $role->group_label,
            'options' => $this->roleOptions($role, $teams, $params, $tableNames),
        ];
    }

    /**
     * Team catalog roles for programs that have a team slice on this plan.
     *
     * @return Collection<int, object>
     */
    private function teamCatalogRoles(int $planId, PlanParameter $params): Collection
    {
        $programIds = [];
        foreach (ProgramPresence::attachedProgramIdsForPlan($planId) as $programId) {
            if (RoleDifferentiation::optionCount($programId, 'team', $params) > 0) {
                $programIds[] = $programId;
            }
        }
        if ($programIds === []) {
            return collect();
        }

        return DB::table('m_role as r')
            ->leftJoin('m_first_program as fp', 'r.first_program', '=', 'fp.id')
            ->where('r.differentiation_parameter', 'team')
            ->where('r.public_plan', 1)
            ->whereIn('r.first_program', $programIds)
            ->select([
                'r.id',
                'r.name',
                'r.name_short',
                'r.sequence',
                'r.first_program',
                'r.differentiation_parameter',
                'r.preview_matrix',
                'r.pdf_export',
                'r.public_plan',
                'r.staffable',
                'r.group_label',
                'fp.name as first_program_name',
                'fp.display_name as first_program_display_name',
                'fp.color_hex',
                'fp.logo_stem',
                'fp.logo_white',
                'fp.sequence as first_program_sequence',
            ])
            ->get();
    }

    /**
     * Role-filtered schedule.
     *
     * $projectOntoEventDay=false compares against the real Berlin date and time,
     * so visitors looking ahead of the event still see every upcoming item.
     */
    public function getSchedule(int $planId, array $query, bool $projectOntoEventDay = true): array
    {
        $plan = DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->select('plan.id', 'event.date as event_date', 'event.days as event_days')
            ->first();
        if (! $plan) {
            abort(404, 'Plan not found');
        }

        $role = (int) ($query['role'] ?? 14);
        if ($role < 1) {
            $role = 14;
        }

        $team = isset($query['team']) && $query['team'] !== '' ? (int) $query['team'] : null;
        $lane = isset($query['lane']) && $query['lane'] !== '' ? (int) $query['lane'] : null;
        $table = isset($query['table']) && $query['table'] !== '' ? (int) $query['table'] : null;
        $tablePair = isset($query['table_pair']) && $query['table_pair'] !== '' ? (int) $query['table_pair'] : null;
        $includeExpired = ! isset($query['expired']) || $query['expired'] === 'yes' || $query['expired'] === '1' || $query['expired'] === true;

        $now = $this->resolveNow(
            $query['now'] ?? null,
            $plan->event_date ? (string) $plan->event_date : null,
            max(1, (int) ($plan->event_days ?? 1)),
            $projectOntoEventDay,
        );
        $params = $this->planParameters($planId);

        $rows = $this->audience->rows($planId, [$role], null);

        $exploreGroups = DB::table('activity')
            ->whereIn('id', $rows->pluck('activity_id')->filter()->all())
            ->pluck('explore_group', 'id');

        $rows = $rows->filter(function ($row) use ($team, $lane, $table, $tablePair, $role, $params, $exploreGroups) {
            if (! RoleScheduleSlice::matches(
                $row,
                $lane,
                $table,
                $team,
                fn (object $activity, int $teamNumber): bool => $this->activityMatchesTeam($activity, $teamNumber),
                $tablePair,
            )) {
                return false;
            }

            return $this->matchesExploreHalfDay($row, $role, $team, $lane, $params, $exploreGroups);
        })->values();

        $rows = $this->audience->window($rows, $includeExpired ? 'full' : 'rest', $now, 0);

        return [
            'plan_id' => $planId,
            'role' => $role,
            'team' => $team,
            'lane' => $lane,
            'table' => $table,
            'now' => $now->format('Y-m-d H:i'),
            'expired' => $includeExpired ? 'yes' : 'no',
            'groups' => $this->audience->present($rows),
        ];
    }

    /**
     * Where the practice tables / mats are, per program. A program is left out as soon as one has no room yet.
     *
     * @return array<int, array{label:string,rooms:list<array{name:string,navigation:?string,accessible:bool}>}>
     */
    private function practiceRooms(int $planId): array
    {
        $result = [];
        foreach ($this->practiceTables->roomsByProgram($planId) as $programId => $entry) {
            if (in_array(null, $entry['rooms'], true)) {
                continue;
            }
            $result[$programId] = [
                'label' => $entry['label'],
                'rooms' => array_map(fn (object $room): array => [
                    'name' => (string) $room->name,
                    'navigation' => trim((string) ($room->navigation ?? '')) !== '' ? trim((string) $room->navigation) : null,
                    'accessible' => $room->accessible === null ? true : (bool) $room->accessible,
                ], $entry['rooms']),
            ];
        }

        return $result;
    }

    /**
     * First with-team meeting per jury slot on one lane (visitor jury-group overview).
     *
     * @return array{plan_id:int,program:int,lane:int,meetings:list<array{start_time:mixed,team:int,label:string}>}
     */
    public function getLaneMeetings(int $planId, int $firstProgram, int $lane): array
    {
        $plan = DB::table('plan')->where('id', $planId)->first();
        if (! $plan) {
            abort(404, 'Plan not found');
        }

        $meetings = [];
        if ($firstProgram >= 1 && $lane >= 1) {
            $teams = $this->teamsByPlanNumber($planId);
            $rows = DB::table('activity as a')
                ->join('activity_group as ag', 'a.activity_group', '=', 'ag.id')
                ->join('m_activity_type_detail as atd', 'a.activity_type_detail', '=', 'atd.id')
                ->where('ag.plan', $planId)
                ->where('atd.first_program', $firstProgram)
                ->where('a.jury_lane', $lane)
                ->whereIn('atd.code', self::LANE_MEETING_CODES)
                ->whereNotNull('a.jury_team')
                ->where('a.jury_team', '>', 0)
                ->orderBy('a.start')
                ->get([
                    'a.start as start_time',
                    'a.jury_team as team',
                ]);

            $seen = [];
            foreach ($rows as $row) {
                $team = (int) $row->team;
                if (isset($seen[$team])) {
                    continue;
                }
                $seen[$team] = true;
                $meetings[] = [
                    'start_time' => $row->start_time,
                    'team' => $team,
                    'label' => $this->teamPickerLabel($team, $teams[$firstProgram][$team] ?? null),
                ];
            }
        }

        return [
            'plan_id' => $planId,
            'program' => $firstProgram,
            'lane' => $lane,
            'meetings' => $meetings,
        ];
    }

    /**
     * Matches on one robot-game table (visitor table overview). Robot-check omitted.
     *
     * @return array{plan_id:int,program:int,table:int,matches:list<array{start_time:mixed,team:int,label:string}>}
     */
    public function getTableMatches(int $planId, int $firstProgram, int $table): array
    {
        $plan = DB::table('plan')->where('id', $planId)->first();
        if (! $plan) {
            abort(404, 'Plan not found');
        }

        $matches = [];
        if ($firstProgram >= 1 && $table >= 1) {
            $teams = $this->teamsByPlanNumber($planId);
            $volunteersPublic = $this->volunteers->isPublic($planId);
            $rows = DB::table('activity as a')
                ->join('activity_group as ag', 'a.activity_group', '=', 'ag.id')
                ->join('m_activity_type_detail as atd', 'a.activity_type_detail', '=', 'atd.id')
                ->where('ag.plan', $planId)
                ->where('atd.first_program', $firstProgram)
                ->whereIn('atd.code', self::TABLE_MATCH_CODES)
                ->where(function ($q) use ($table) {
                    $q->where('a.table_1', $table)->orWhere('a.table_2', $table);
                })
                ->orderBy('a.start')
                ->get([
                    'a.start as start_time',
                    'a.table_1',
                    'a.table_1_team',
                    'a.table_2',
                    'a.table_2_team',
                    'a.volunteer_team',
                ]);

            foreach ($rows as $row) {
                $team = null;
                if ((int) $row->table_1 === $table) {
                    $team = $row->table_1_team !== null ? (int) $row->table_1_team : null;
                } elseif ((int) $row->table_2 === $table) {
                    $team = $row->table_2_team !== null ? (int) $row->table_2_team : null;
                }
                if ($team === null) {
                    continue;
                }
                if ($team === 0) {
                    // The empty place keeps 0 in the database; the volunteer is only named once released.
                    $volunteer = (int) $row->volunteer_team;
                    $named = $volunteersPublic && $volunteer >= 1;
                    $matches[] = [
                        'start_time' => $row->start_time,
                        'team' => $named ? $volunteer : 0,
                        'label' => $named
                            ? $this->teamPickerLabel($volunteer, $teams[$firstProgram][$volunteer] ?? null).VolunteerTeams::SUFFIX
                            : self::EMPTY_PLACE_LABEL,
                        'volunteer' => true,
                    ];

                    continue;
                }
                $matches[] = [
                    'start_time' => $row->start_time,
                    'team' => $team,
                    'label' => $this->teamPickerLabel($team, $teams[$firstProgram][$team] ?? null),
                    'volunteer' => false,
                ];
            }
        }

        return [
            'plan_id' => $planId,
            'program' => $firstProgram,
            'table' => $table,
            'matches' => $matches,
        ];
    }

    /**
     * Empty places of the robot game that nobody is named for yet, for the "volunteers wanted" line.
     * Only for the online schedule (level 4), only matches that have not ended.
     *
     * @return array{plan_id:int,places:list<array<string,mixed>>}
     */
    public function openVolunteerPlaces(int $planId, ?string $nowParam = null): array
    {
        $plan = DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->select('plan.id', 'plan.event as event_id', 'event.date as event_date', 'event.days as event_days')
            ->first();
        if (! $plan) {
            abort(404, 'Plan not found');
        }
        $now = $this->resolveNow(
            $nowParam,
            $plan->event_date ? (string) $plan->event_date : null,
            max(1, (int) ($plan->event_days ?? 1)),
        );
        $teams = $this->teamsByPlanNumber($planId);
        $tableNames = $this->tableNamesForEvent((int) $plan->event_id);
        $counts = [];
        try {
            $params = PlanParameter::load($planId);
            foreach ([3, 8] as $fp) {
                $counts[$fp] = max(0, (int) $params->get(TableFieldLabels::countParamName($fp), 0));
            }
        } catch (\Throwable) {
        }

        $open = array_values(array_filter(
            $this->volunteers->openPlaces($planId),
            fn (array $place): bool => ! Carbon::parse($place['end'], EventDayClock::TZ)->lt($now),
        ));

        // The group of the robot check (or alliance talk) and the match, in the format of the schedule, so a click
        // can open the same detail as a card of one's own plan. The plan of a team does not carry this match.
        $rowsByProgram = [];
        foreach (array_unique(array_column($open, 'program')) as $program) {
            $role = FirstProgram::tryFrom((int) $program)?->audienceRoleId();
            $rowsByProgram[$program] = $role === null ? collect() : $this->audience->rows($planId, [$role], null);
        }

        $places = [];
        foreach ($open as $place) {
            $fp = $place['program'];
            $rows = $rowsByProgram[$fp]->filter(fn ($row) => in_array((int) $row->activity_id, $place['activities'], true))->values();
            $group = $this->audience->present($rows)[0] ?? null;
            $places[] = [
                'program' => $fp,
                'round' => $place['round'],
                'check_start' => $place['check_start'],
                'start' => $place['start'],
                'end' => $place['end'],
                'table' => $place['table'],
                'table_label' => TableFieldLabels::effective($fp, $place['table'], $tableNames[$fp][$place['table']] ?? null, $counts[$fp] ?? 0),
                'opponent' => $place['opponent'],
                'opponent_label' => $this->teamPickerLabel($place['opponent'], $teams[$fp][$place['opponent']] ?? null),
                'group' => $group,
            ];
        }

        return ['plan_id' => $planId, 'places' => $places];
    }

    /**
     * @param  array<int, array<int, string>>  $tableNames
     */
    private function roleOptions(object $role, array $teams, PlanParameter $params, array $tableNames): array
    {
        $parameter = $role->differentiation_parameter;
        $firstProgram = $role->first_program !== null ? (int) $role->first_program : null;
        $count = RoleDifferentiation::optionCount($firstProgram, $parameter, $params);

        if (in_array($parameter, ['lane', 'table', 'team'], true)) {
            $options = [];
            $groupLabel = trim((string) ($role->group_label ?? ''));
            // Two Explore groups on one day: the picker tells teams and judge lanes apart by half day.
            $firstGroupSize = null;
            if ($firstProgram === FirstProgram::EXPLORE->value
                && in_array((int) $params->get('e_mode', 0), [ExploreMode::DECOUPLED_BOTH->value, ExploreMode::HYBRID_BOTH->value], true)) {
                $firstGroupSize = match ($parameter) {
                    'team' => max(0, (int) $params->get('e1_teams', 0)),
                    'lane' => max(0, (int) $params->get('e1_lanes', 0)),
                    default => null,
                };
            }
            for ($i = 1; $i <= $count; $i++) {
                $label = "{$role->name} {$i}";
                $noshow = false;
                $team = null;

                if ($parameter === 'team' && $firstProgram) {
                    $team = $teams[$firstProgram][$i] ?? null;
                    $label = $this->teamPickerLabel($i, $team);
                    $name = trim((string) ($team['name'] ?? ''));
                    if ($name !== '') {
                        $noshow = (bool) ($team['noshow'] ?? false);
                    }
                } elseif ($parameter === 'table' && $firstProgram) {
                    $label = TableFieldLabels::effective(
                        $firstProgram,
                        $i,
                        $tableNames[$firstProgram][$i] ?? null,
                        $count
                    );
                } elseif (in_array($parameter, ['lane', 'table'], true) && $groupLabel !== '') {
                    $label = $groupLabel.' '.$i;
                }

                $option = [
                    'value' => $i,
                    'label' => $label,
                    'parameter' => $parameter ?: 'team',
                    'noshow' => $noshow,
                ];
                if ($firstGroupSize !== null && $firstGroupSize > 0) {
                    $option['section'] = $i <= $firstGroupSize ? 'Vormittag' : 'Nachmittag';
                }
                if ($parameter === 'team') {
                    $org = trim((string) ($team['organization'] ?? ''));
                    $loc = trim((string) ($team['location'] ?? ''));
                    $option['organization'] = $org !== '' ? $org : null;
                    $option['location'] = $loc !== '' ? $loc : null;
                    $option['room'] = $team['room'] ?? null;
                }
                $options[] = $option;
            }

            if ($options === []) {
                return [[
                    'value' => null,
                    'label' => $role->name.' (keine Unterteilung konfiguriert)',
                    'parameter' => null,
                    'noshow' => false,
                ]];
            }

            return $options;
        }

        return [[
            'value' => null,
            'label' => $role->name,
            'parameter' => null,
            'noshow' => false,
        ]];
    }

    public function planParameters(int $planId): array
    {
        return DB::table('plan_param_value')
            ->join('m_parameter', 'm_parameter.id', '=', 'plan_param_value.parameter')
            ->where('plan_param_value.plan', $planId)
            ->pluck('plan_param_value.set_value', 'm_parameter.name')
            ->all();
    }

    /**
     * @return list<array{id:int,display_name:string,official_name:string,sequence:int,logo_stem:?string,logo_white:?string,color_hex:string}>
     */
    private function eventPrograms(int $eventId): array
    {
        $rows = DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $eventId)
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->get([
                'fp.id',
                'fp.name',
                'fp.display_name',
                'fp.sequence',
                'fp.logo_stem',
                'fp.logo_white',
                'fp.color_hex',
            ]);

        $programs = [];
        foreach ($rows as $row) {
            $display = trim((string) ($row->display_name ?? ''));
            $display = $display !== '' ? $display : (string) $row->name;
            $programs[] = [
                'id' => (int) $row->id,
                'display_name' => $display,
                'official_name' => ProgramCatalog::officialNameHtml((int) $row->id, $display),
                'sequence' => (int) $row->sequence,
                'logo_stem' => $row->logo_stem,
                'logo_white' => $row->logo_white,
                'color_hex' => $row->color_hex ?: '888888',
            ];
        }

        return $programs;
    }

    /**
     * @return array<int, array<int, array{name:string,location:?string,organization:?string,room:?array{name:string,navigation:?string,accessible:bool},noshow:bool,team_number_hot:int|null}>>
     */
    private function teamsByPlanNumber(int $planId): array
    {
        $rows = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->leftJoin('room', 'room.id', '=', 'team_plan.room')
            ->where('team_plan.plan', $planId)
            ->select([
                'team_plan.team_number_plan',
                'team.first_program',
                'team.name',
                'team.location',
                'team.organization',
                'room.name as room_name',
                'room.navigation_instruction as room_navigation',
                'room.is_accessible as room_is_accessible',
                'team.team_number_hot',
                'team_plan.noshow',
            ])
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $fp = (int) $row->first_program;
            $num = (int) $row->team_number_plan;
            $hot = $row->team_number_hot;
            $map[$fp][$num] = [
                'name' => $row->name,
                'location' => $row->location,
                'organization' => $row->organization,
                'room' => $this->roomHint(
                    $row->room_name ?? null,
                    $row->room_navigation ?? null,
                    $row->room_is_accessible ?? null,
                ),
                'noshow' => (bool) $row->noshow,
                'team_number_hot' => $hot !== null && $hot !== '' ? (int) $hot : null,
            ];
        }

        return $map;
    }

    /**
     * @return array{name:string,navigation:?string,accessible:bool}|null
     */
    private function roomHint(?string $name, ?string $navigation, mixed $accessible): ?array
    {
        $label = trim((string) $name);
        if ($label === '') {
            return null;
        }
        $nav = trim((string) $navigation);

        return [
            'name' => $label,
            'navigation' => $nav !== '' ? $nav : null,
            'accessible' => $accessible === null ? true : (bool) $accessible,
        ];
    }

    /**
     * @param  array{name:string,location:?string,organization:?string,room:?array{name:string,navigation:?string,accessible:bool},noshow:bool,team_number_hot:int|null}|null  $team
     */
    private function teamPickerLabel(int $slot, ?array $team): string
    {
        $name = trim((string) ($team['name'] ?? ''));
        if ($name !== '') {
            $hot = $team['team_number_hot'] ?? null;
            $hotStr = $hot !== null && $hot !== '' ? (string) $hot : '';

            return $hotStr !== '' ? "{$name} ({$hotStr})" : $name;
        }

        return sprintf('T%02d (Noch nicht angemeldet)', $slot);
    }

    /**
     * @return array<int, array<int, string>> first_program => [table_number => table_name]
     */
    private function tableNamesForEvent(int $eventId): array
    {
        $map = [];
        foreach (
            DB::table('table_event')
                ->where('event', $eventId)
                ->get(['first_program', 'table_number', 'table_name']) as $row
        ) {
            $fp = (int) $row->first_program;
            $num = (int) $row->table_number;
            $name = trim((string) ($row->table_name ?? ''));
            if ($name === '') {
                continue;
            }
            $map[$fp][$num] = $name;
        }

        return $map;
    }

    private function activityMatchesTeam(object $row, int $team): bool
    {
        $code = (string) ($row->activity_type_code ?? '');
        $groupCode = (string) ($row->group_activity_type_code ?? '');
        $atd = (int) ($row->activity_type_detail_id ?? 0);
        $groupAtd = (int) ($row->activity_type_detail ?? $row->activity_type_group ?? 0);

        if (in_array($code, self::WITH_TEAM_CODES, true) || in_array($atd, [1, 17, 42], true)) {
            return (int) ($row->team ?? 0) === $team;
        }

        if (in_array($code, self::TABLE_MATCH_CODES, true) || $atd === 15) {
            $t1 = $row->table_1_team !== null ? (int) $row->table_1_team : null;
            $t2 = $row->table_2_team !== null ? (int) $row->table_2_team : null;
            if ($t1 === $team || $t2 === $team) {
                return true;
            }
            $robotGameGroup = in_array($groupCode, self::ROBOT_GAME_GROUP_CODES, true)
                || in_array($groupAtd, [8, 9, 10, 11], true);
            if (! $robotGameGroup && ($t1 === null || $t2 === null)) {
                return true;
            }

            return false;
        }

        if (in_array($code, self::TABLE_SIDE_CODES, true) || $atd === 16) {
            return (int) ($row->table_1_team ?? 0) === $team
                || (int) ($row->table_2_team ?? 0) === $team;
        }

        if (in_array($code, self::SLOT_BLOCK_CODES, true) || in_array($atd, [64, 65], true)) {
            return (int) ($row->slot_team ?? 0) === $team;
        }

        // On stage one team presents and all the others watch.
        return $row->team === null || in_array($code, StagePresentationBlock::CODES, true);
    }

    public function matchesExploreHalfDay(
        object $row,
        int $role,
        ?int $team,
        ?int $lane,
        array $params,
        Collection $exploreGroups,
    ): bool {
        if (! in_array($role, [8, 9, ExploreGroups::JUDGE_LEAD_ROLE], true)) {
            return true;
        }

        $eMode = (int) ($params['e_mode'] ?? 0);
        if (! in_array($eMode, [5, 8], true)) {
            return true;
        }

        $exploreGroup = $exploreGroups->get((int) $row->activity_id);
        if ($exploreGroup === null) {
            return true;
        }

        $expected = 1;
        if ($role === ExploreGroups::JUDGE_LEAD_ROLE) {
            // Only with teams in both groups there is a second person for the afternoon.
            if ((int) ($params['e1_teams'] ?? 0) <= 0 || (int) ($params['e2_teams'] ?? 0) <= 0) {
                return true;
            }
        } elseif ($role === 8) {
            $e1Teams = (int) ($params['e1_teams'] ?? 0);
            if ($team !== null && $team > $e1Teams) {
                $expected = 2;
            }
        } else {
            $e1Lanes = (int) ($params['e1_lanes'] ?? 0);
            if ($lane !== null && $lane > $e1Lanes) {
                $expected = 2;
            }
        }

        return (int) $exploreGroup === $expected;
    }

    /**
     * Resolve “now” for expired filtering.
     * Explicit ?now= wins. Otherwise use the shared event-day clock (also what
     * the Cockpit timeshift tool compares against), or the real Berlin clock
     * when not projecting onto the event day.
     */
    private function resolveNow(?string $nowParam, ?string $eventDate = null, int $eventDays = 1, bool $projectOntoEventDay = true): Carbon
    {
        if ($nowParam && preg_match('/^(\d{2}|\d{4})-(\d{1,2})-(\d{1,2})[ T+](\d{1,2}):(\d{1,2})$/', urldecode(str_replace('+', ' ', $nowParam)), $m)) {
            $year = strlen($m[1]) === 2 ? '20'.$m[1] : $m[1];

            return Carbon::createFromFormat(
                'Y-m-d H:i',
                sprintf('%s-%02d-%02d %02d:%02d', $year, $m[2], $m[3], $m[4], $m[5]),
                EventDayClock::TZ
            );
        }

        if (! $projectOntoEventDay) {
            return now(EventDayClock::TZ);
        }

        return EventDayClock::pivot($eventDate, $eventDays);
    }

    private static function storedPng(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private static function wifiQrPng(object $plan): ?string
    {
        if (trim((string) ($plan->wifi_ssid ?? '')) === '') {
            return null;
        }

        return self::storedPng($plan->wifi_qrcode ?? null);
    }
}
