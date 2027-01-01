<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Services\ActivityFetcherService;
use App\Services\RoleFetcherService;
use App\Services\RolesPreviewGridService;
use App\Services\TeamsPreviewGridService;
use App\Support\OverviewPlanStyle;
use App\Support\PlanParameter;
use App\Support\ProgramPresence;
use App\Support\TableFieldLabels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PlanPreviewController extends Controller
{
    /** Coaches briefings: not visible to preview_matrix helper roles, still shown in Überblick. */
    private const OVERVIEW_COACH_BRIEFING_CODES = [
        'c_briefing',
        'e_briefing_coach',
        'e1_briefing_coach',
        'e2_briefing_coach',
        'f8_briefing',
    ];

    public function __construct(
        private ActivityFetcherService $activities,
        private RoleFetcherService $roles,
        private PlanExportController $planExport
    ) {}

    /**
     * Distinct catalog roles that have schedule work in this plan.
     */
    public function planRoles(int $planId, Request $request): JsonResponse
    {
        $exists = DB::table('plan')->where('id', $planId)->exists();
        if (! $exists) {
            return response()->json(['error' => 'Plan not found'], 404);
        }

        $includePast = filter_var($request->query('include_past', false), FILTER_VALIDATE_BOOLEAN);

        $roles = $this->roles->fetchRoles($planId, $includePast)->map(static function ($role) {
            return [
                'id' => (int) $role->id,
                'name' => $role->name,
                'name_short' => $role->name_short,
                'sequence' => (int) $role->sequence,
                'first_program' => $role->first_program !== null ? (int) $role->first_program : null,
                'first_program_name' => $role->first_program_name,
                'color_hex' => $role->color_hex,
                'logo_stem' => $role->logo_stem,
                'logo_white' => $role->logo_white,
                'differentiation_parameter' => $role->differentiation_parameter,
                'preview_matrix' => (int) $role->preview_matrix === 1,
                'pdf_export' => (int) $role->pdf_export === 1,
                'staffable' => (int) $role->staffable === 1,
            ];
        })->values();

        return response()->json([
            'plan_id' => $planId,
            'roles' => $roles,
        ]);
    }

    public function previewOverview(int $planId)
    {
        $previewRoles = $this->roles->fetchRoles($planId)
            ->filter(fn ($role) => (int) $role->preview_matrix === 1)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $data = $this->planExport->getEventOverviewData(
            $planId,
            $previewRoles,
            false,
            self::OVERVIEW_COACH_BRIEFING_CODES,
        );
        $data['columnNames'] = OverviewPlanStyle::sortColumnsByProgramSequence($data['columnNames']);

        // Return the data in the same format as other preview methods
        return response()->json([
            'html' => view('preview.event-overview', $data)->render(),
            'success' => true,
        ]);
    }

    /**
     * Überblick-style roles grid (5-minute activity columns).
     */
    public function previewRolesGrid(int $planId, RolesPreviewGridService $grid)
    {
        $data = $grid->build($planId);

        return response()->json([
            'html' => view('preview.roles-grid', [
                'programs' => $data['programs'],
                'eventsByDay' => $data['eventsByDay'],
                'hasOverlaps' => $data['has_overlaps'],
            ])->render(),
            'programs' => array_map(static fn (array $p) => [
                'id' => $p['id'],
                'label' => $p['label'],
                'logo' => $p['logo'],
            ], $data['programs']),
            'success' => true,
        ]);
    }

    /**
     * Überblick-style teams grid (5-minute columns, name_short + lane/table cells).
     */
    public function previewTeamsGrid(int $planId, TeamsPreviewGridService $grid)
    {
        $data = $grid->build($planId);

        return response()->json([
            'html' => view('preview.teams-grid', [
                'programs' => $data['programs'],
                'eventsByDay' => $data['eventsByDay'],
                'hasOverlaps' => $data['has_overlaps'],
            ])->render(),
            'programs' => array_map(static fn (array $p) => [
                'id' => $p['id'],
                'label' => $p['label'],
                'logo' => $p['logo'],
            ], $data['programs']),
            'success' => true,
        ]);
    }

    /**
     * Match-Plan preview for Challenge and/or Future 8+.
     * Query: first_program (3|8) — required when both are on; otherwise defaults to the only/lead program.
     */
    public function previewRobotGame(Request $request, int $plan)
    {
        $params = PlanParameter::load($plan);
        $presence = ProgramPresence::forPlan($plan, $params);
        $programs = $presence->challengeShapedOnIds();

        if ($programs === []) {
            return response()->json([
                'has_challenge' => false,
                'has_match_plan' => false,
                'programs' => [],
                'first_program' => null,
                'rounds' => [],
                'team_summary' => [],
                'place_labels' => [],
            ]);
        }

        $requested = $request->query('first_program');
        if ($requested !== null && $requested !== '') {
            $firstProgram = (int) $requested;
            if (! in_array($firstProgram, $programs, true)) {
                return response()->json([
                    'message' => 'first_program is not on for this plan',
                    'programs' => $programs,
                ], 422);
            }
        } elseif (count($programs) === 1) {
            $firstProgram = $programs[0];
        } else {
            $firstProgram = $presence->leadProgramId() ?? $programs[0];
        }

        $isTwoDayEvent = (bool) $params->get('g_finale');

        $matches = DB::table('match')
            ->where('plan', $plan)
            ->where('first_program', $firstProgram)
            ->orderBy('round')
            ->orderBy('match_no')
            ->get();

        $rounds = [];
        if ($isTwoDayEvent) {
            $testRoundGroupCode = $firstProgram === FirstProgram::FUTURE_8->value
                ? 'f8_test_round'
                : 'r_test_round';
            $matchCode = $firstProgram === FirstProgram::FUTURE_8->value
                ? 'f8_r_match'
                : 'r_match';

            $rTestRoundGroupAtdId = DB::table('m_activity_type_detail')->where('code', $testRoundGroupCode)->value('id');
            $rMatchAtdId = DB::table('m_activity_type_detail')->where('code', $matchCode)->value('id');

            $testRoundActivities = DB::table('activity as a')
                ->join('activity_group as ag', 'a.activity_group', '=', 'ag.id')
                ->where('ag.plan', $plan)
                ->where('ag.activity_type_detail', $rTestRoundGroupAtdId)
                ->where('a.activity_type_detail', $rMatchAtdId)
                ->orderBy('a.start')
                ->orderBy('a.id')
                ->get([
                    'a.id',
                    'a.activity_group',
                    'a.table_1',
                    'a.table_1_team',
                    'a.table_2',
                    'a.table_2_team',
                ]);

            $groupedTestRounds = $testRoundActivities->groupBy('activity_group')->values();
            foreach ($groupedTestRounds as $idx => $groupMatches) {
                $rounds[] = [
                    'round' => null,
                    'name' => 'Testrunde ' . ($idx + 1),
                    'matches' => $groupMatches->values()->map(function ($match, $matchIdx) {
                        return [
                            'match_id' => $match->id,
                            'match_no' => $matchIdx + 1,
                            'table_1' => $match->table_1,
                            'table_1_team' => $match->table_1_team,
                            'table_2' => $match->table_2,
                            'table_2_team' => $match->table_2_team,
                        ];
                    })->toArray(),
                ];
            }

            foreach ($this->distinctMatchRounds($matches, scoringOnly: true) as $roundNum) {
                $roundPayload = $this->previewRoundPayload($matches, $roundNum);
                if ($roundPayload === null) {
                    continue;
                }
                $rounds[] = $roundPayload;
            }
        } else {
            foreach ($this->distinctMatchRounds($matches, scoringOnly: false) as $roundNum) {
                $roundPayload = $this->previewRoundPayload($matches, $roundNum);
                if ($roundPayload === null) {
                    continue;
                }
                $rounds[] = $roundPayload;
            }
        }

        $robotGameMatches = $matches->filter(fn ($match) => (int) $match->round >= 1);

        $allTeams = collect();
        foreach ($robotGameMatches as $match) {
            if ($match->table_1_team > 0) {
                $allTeams->push($match->table_1_team);
            }
            if ($match->table_2_team > 0) {
                $allTeams->push($match->table_2_team);
            }
        }
        $uniqueTeams = $allTeams->unique()->sort()->values();

        $teamSummary = [];
        foreach ($uniqueTeams as $team) {
            $teamMatches = $robotGameMatches->filter(function ($match) use ($team) {
                return $match->table_1_team == $team || $match->table_2_team == $team;
            });

            $tables = [];
            $opponents = [];

            foreach ($teamMatches as $match) {
                $table = $match->table_1_team == $team ? $match->table_1 : $match->table_2;
                $tables[] = $table;

                $opponent = $match->table_1_team == $team ? $match->table_2_team : $match->table_1_team;
                if ($opponent > 0) {
                    $opponents[] = $opponent;
                }
            }

            $teamSummary[] = [
                'team' => $team,
                'different_tables' => count(array_unique($tables)),
                'different_opponents' => count(array_unique($opponents)),
            ];
        }

        return response()->json([
            'has_challenge' => in_array(FirstProgram::CHALLENGE->value, $programs, true),
            'has_match_plan' => true,
            'programs' => $programs,
            'first_program' => $firstProgram,
            'rounds' => $rounds,
            'team_summary' => $teamSummary,
            'place_labels' => $this->placeLabelsForPlanProgram($plan, $firstProgram, $params),
        ]);
    }

    /**
     * Distinct match.round values in order. Scoring-only skips the Testrunde (round 0).
     *
     * @return list<int>
     */
    private function distinctMatchRounds(Collection $matches, bool $scoringOnly): array
    {
        $nums = $matches->pluck('round')
            ->map(fn ($round) => (int) $round)
            ->unique()
            ->sort()
            ->values();

        if ($scoringOnly) {
            $nums = $nums->filter(fn (int $round) => $round >= 1)->values();
        }

        return $nums->all();
    }

    /**
     * @return array{round: int, name: string, matches: list<array<string, mixed>>}|null
     */
    private function previewRoundPayload(Collection $matches, int $roundNum): ?array
    {
        $roundMatches = $matches->where('round', $roundNum)->sortBy('match_no')->values();
        if ($roundMatches->isEmpty()) {
            return null;
        }

        return [
            'round' => $roundNum,
            'name' => $roundNum === 0 ? 'Testrunde' : 'Runde '.$roundNum,
            'matches' => $roundMatches->map(function ($match) {
                return [
                    'match_id' => $match->id,
                    'match_no' => $match->match_no,
                    'table_1' => $match->table_1,
                    'table_1_team' => $match->table_1_team,
                    'table_2' => $match->table_2,
                    'table_2_team' => $match->table_2_team,
                    'volunteer_team' => $match->volunteer_team,
                    'volunteer_fit' => $match->volunteer_fit,
                ];
            })->toArray(),
        ];
    }

    /**
     * Effective Tisch / Matte labels for slots 1..count (custom override or default).
     *
     * @return list<string>
     */
    private function placeLabelsForPlanProgram(int $planId, int $firstProgram, PlanParameter $params): array
    {
        $tableCount = max(0, (int) $params->get(TableFieldLabels::countParamName($firstProgram), 0));
        if ($tableCount < 1) {
            return [];
        }

        $eventId = (int) DB::table('plan')->where('id', $planId)->value('event');
        $customs = [];
        if ($eventId > 0) {
            foreach (
                DB::table('table_event')
                    ->where('event', $eventId)
                    ->where('first_program', $firstProgram)
                    ->get(['table_number', 'table_name']) as $row
            ) {
                $customs[(int) $row->table_number] = $row->table_name;
            }
        }

        $labels = [];
        for ($i = 1; $i <= $tableCount; $i++) {
            $labels[] = TableFieldLabels::effective(
                $firstProgram,
                $i,
                $customs[$i] ?? null,
                $tableCount
            );
        }

        return $labels;
    }

    /**
     * Get raw activities for power-user debugging view
     */
    public function previewActivities(int $plan)
    {
        $user = request()->user();
        if (!$user || !$user->isFlowAdmin()) {
            return response()->json(['error' => 'Forbidden - admin role required'], 403);
        }

        // Fetch all activities with comprehensive data
        $activities = $this->activities->fetchActivities(
            $plan,
            roles: [],                 // keine Rollen → alles selektieren
            includeRooms: true,        // Enable to get room data
            includeGroupMeta: true,    // Enable to get group names
            includeActivityMeta: false,
            includeTeamNames: false,
            freeBlocks: true
        );

        // Group by Activity Group (same logic as PlanActivityController)
        $groups = [];
        foreach ($activities as $activity) {
            $groupId = $activity->activity_group_id;
            $activityId = $activity->activity_id;

            if (! isset($groups[$groupId])) {
                $groups[$groupId] = [
                    'activity_group_id' => $groupId,
                    'activity_group_name' => $activity->group_atd_name ?? 'Unknown Group',
                    'explore_group' => $activity->group_explore_group ?? null,
                    'activities' => [],
                ];
            }

            // Check if activity already exists (handle duplicates from room joins)
            if (! isset($groups[$groupId]['activities'][$activityId])) {
                $groups[$groupId]['activities'][$activityId] = [
                    'activity_id' => $activity->activity_id,
                    'start_time' => $activity->start_time,
                    'end_time' => $activity->end_time,
                    'program' => $activity->program_name,
                    'activity_name' => $activity->activity_name,
                    'lane' => $activity->lane,
                    'team' => $activity->team,
                    'table_1_team' => $activity->table_1_team,
                    'table_2_team' => $activity->table_2_team,
                    'table_1' => $activity->table_1,
                    'table_2' => $activity->table_2,
                    'slot_team' => $activity->slot_team !== null && $activity->slot_team !== '' ? (int) $activity->slot_team : null,
                    'room_type_name' => $activity->room_type_name ?? '',
                ];
            } else {
                // Update room info if current row has better room data
                if (empty($groups[$groupId]['activities'][$activityId]['room_type_name']) && ! empty($activity->room_type_name)) {
                    $groups[$groupId]['activities'][$activityId]['room_type_name'] = $activity->room_type_name;
                }
            }
        }

        // Convert associative activities arrays to indexed arrays
        foreach ($groups as &$group) {
            $group['activities'] = array_values($group['activities']);
        }

        return response()->json([
            'groups' => array_values($groups),
        ]);
    }
}
