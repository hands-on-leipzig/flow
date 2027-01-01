<?php

namespace App\Http\Controllers\Api;

use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Export\Teams\TeamsPeopleSpreadsheetSource;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Enums\FirstProgram;
use App\Support\PlanParameter;
use App\Support\ProgramCatalog;
use App\Support\ProgramPresence;
use App\Support\TeamSlotSchedule;
use App\Support\ProgramSlugsFilter;
use App\Support\TeamNumbersFilter;
use App\Support\SpreadsheetExportVariant;
use App\Models\Team;
use App\Models\TeamPlan;
use App\Models\Plan;
use App\Http\Controllers\Api\PlanController;
use App\Services\EventAttentionService;
use App\Services\NoShowService;
use App\Services\PublicScheduleAccess;
use App\Services\StagePresentationPlanSync;
use App\Services\TeamJuryAssignmentService;
use App\Services\TeamSyncService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;


class TeamController extends Controller
{
    public $table = 'team';
    public $hasTimestamps = false;

    public $fillable = [
        'id',
        'first_program',
        'name',
        'event',
        'team_number_hot',
        'location',
        'organization',
    ];

    public function index(Request $request, Event $event)
    {
        $programParam = $request->query('program');
        $sortBy = $request->query('sort', 'name'); // 'name' or 'plan_order'

        $program = ProgramCatalog::resolve($programParam);

        if (! $program) {
            return response()->json(['error' => 'Program not found'], 404);
        }

        if (!in_array($sortBy, ['name', 'plan_order'])) {
            return response()->json(['error' => 'Invalid sort parameter'], 400);
        }

        // Get teams with their plan order
        $query = $event->teams()
            ->where('first_program', $program->id)
            ->leftJoin('team_plan', function ($join) use ($event) {
                $join->on('team.id', '=', 'team_plan.team')
                    ->where('team_plan.plan', '=', function ($query) use ($event) {
                        $query->select('id')
                            ->from('plan')
                            ->where('event', $event->id)
                            ->limit(1);
                    });
            })
            ->select('team.*', 'team_plan.team_number_plan', 'team_plan.room', 'team_plan.noshow');

        // Apply sorting based on parameter
        if ($sortBy === 'plan_order') {
            $query->orderBy('team_plan.team_number_plan');
        } else {
            $query->orderBy('team.name')->orderBy('team.team_number_hot');
        }

        $teams = $query->get();

        $plan = Plan::where('event', $event->id)->first();
        if ($plan) {
            $this->attachJuryLanes($teams, $plan->id, (int) $program->id);
        }

        // If Explore teams, include e1_teams and e_mode for frontend to determine morning/afternoon split
        if (strcasecmp((string) $program->name, 'EXPLORE') === 0) {
            if ($plan) {
                $e1Teams = DB::table('plan_param_value')
                    ->join('m_parameter', 'plan_param_value.parameter', '=', 'm_parameter.id')
                    ->where('plan_param_value.plan', $plan->id)
                    ->where('m_parameter.name', 'e1_teams')
                    ->value('plan_param_value.set_value');

                $eMode = DB::table('plan_param_value')
                    ->join('m_parameter', 'plan_param_value.parameter', '=', 'm_parameter.id')
                    ->where('plan_param_value.plan', $plan->id)
                    ->where('m_parameter.name', 'e_mode')
                    ->value('plan_param_value.set_value');

                // Return object with teams and metadata for Explore
                return response()->json([
                    'teams' => $teams,
                    'metadata' => [
                        'e1_teams' => $e1Teams ? (int)$e1Teams : 0,
                        'e_mode' => $eMode ? (int)$eMode : 0
                    ]
                ]);
            }
        }

        // For Challenge or if no plan found, return teams array directly (backward compatible)
        return response()->json($teams);
    }

    public function update(Request $request, Event $event)
    {
        $data = $request->only(['id', 'name', 'noshow']);

        if (!isset($data['id'])) {
            return $this->create($request, $event);
        }

        $team = Team::where('id', $data['id'])->where('event', $event->id)->first();

        if (!$team) {
            return response()->json(['error' => 'Team not found'], 404);
        }

        if (isset($data['name'])) {
            $team->name = $data['name'];
            $team->save();
        }

        if (isset($data['noshow'])) {
            // Counts everywhere: schedule, print, stage selection, Check-In and Cockpit
            app(NoShowService::class)->setInTeamList($event, (int) $team->id, (bool) $data['noshow']);
        }

        // Update attention status after team modification
        app(EventAttentionService::class)->updateEventAttentionStatus($event->id);

        return response()->json(['message' => 'Team updated successfully', 'team' => $team]);
    }

    private function create(Request $request, Event $event)
    {
        $program = ProgramCatalog::resolve($request->get('first_program'));
        if (! $program) {
            return response()->json(['error' => 'Program not found'], 404);
        }
        $team = new Team();
        $team->first_program = $program->id;
        $team->name = $request->get('name');
        $team->event = $event->id;
        $team->team_number_hot = $request->get('team_number_hot');
        $team->location = $request->get('location');
        $team->organization = $request->get('organization');
        $team->save();

        // Sync team_plan entries for existing plans
        $planController = new PlanController();
        $planController->syncTeamPlanForEvent($team->event);

        // Set noshow to false in team_plan for the current event's plan
        $plan = Plan::where('event', $event->id)->first();
        if ($plan) {
            TeamPlan::where('team', $team->id)
                ->where('plan', $plan->id)
                ->update(['noshow' => false]);

            // Renumber team_plan entries sequentially for this program
            $this->renumberTeamPlanForProgram($plan->id, $event->id, $program->id);
        }

        // Update attention status after creating new team
        app(EventAttentionService::class)->updateEventAttentionStatus($team->event);

        return response()->json(['message' => 'Team created successfully', 'team' => $team]);
    }

    /**
     * Team activities per plan slot and the transfer time, per program on the plan.
     * The Reihenfolge page uses it to flag coaches whose teams overlap or are too close.
     */
    public function slotSchedule(Event $event)
    {
        $plan = Plan::where('event', $event->id)->first();
        if (! $plan) {
            return response()->json(['programs' => []]);
        }

        $params = PlanParameter::load((int) $plan->id);
        $presence = ProgramPresence::forPlan((int) $plan->id, $params);

        $programs = [];
        foreach ([FirstProgram::EXPLORE->value, FirstProgram::CHALLENGE->value, FirstProgram::FUTURE_8->value] as $programId) {
            try {
                $transfer = TeamSlotSchedule::transferMinutes($params, $presence, $programId);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $programs[] = [
                'first_program' => $programId,
                'transfer_minutes' => $transfer,
                'slots' => (object) TeamSlotSchedule::bySlot((int) $plan->id, $programId),
            ];
        }

        return response()->json(['programs' => $programs]);
    }

    public function updateOrder(Request $request, Event $event)
    {
        $validated = $request->validate([
            'program' => 'required|string',
            'order' => 'required|array',
            'order.*.team_id' => ['required', 'integer', Rule::exists('team', 'id')->where('event', $event->id)],
            'order.*.order' => 'required|integer|min:1'
        ]);

        $program = ProgramCatalog::resolve($validated['program']);
        if (!$program) {
            return response()->json(['error' => 'Program not found'], 404);
        }

        // Get the plan for this event
        $plan = Plan::where('event', $event->id)->first();
        if (!$plan) {
            return response()->json(['error' => 'No plan found for this event'], 404);
        }

        DB::transaction(function () use ($validated, $plan) {
            $teamIds = collect($validated['order'])->pluck('team_id');
            $existingRows = TeamPlan::where('plan', $plan->id)
                ->whereIn('team', $teamIds)
                ->get(['team', 'room', 'noshow']);
            $roomByTeam = [];
            $noshowByTeam = [];
            foreach ($existingRows as $row) {
                $roomByTeam[$row->team] = $row->room;
                $noshowByTeam[$row->team] = (bool) $row->noshow;
            }

            // Delete existing team_plan entries for this plan and program
            TeamPlan::where('plan', $plan->id)
                ->whereIn('team', $teamIds)
                ->delete();

            // Insert new team order with preserved room assignments and no-show flags
            foreach ($validated['order'] as $item) {
                TeamPlan::create([
                    'team' => $item['team_id'],
                    'plan' => $plan->id,
                    'team_number_plan' => $item['order'],
                    'room' => $roomByTeam[$item['team_id']] ?? null,
                    'noshow' => $noshowByTeam[$item['team_id']] ?? false,
                ]);
            }
            app(StagePresentationPlanSync::class)->applyToPlan((int) $plan->id);
        });

        // Update attention status after reordering teams
        app(EventAttentionService::class)->updateEventAttentionStatus($event->id);

        return response()->json(['message' => 'Team order updated successfully']);
    }

    public function exportPeople(Event $event, DrahtController $drahtController, Request $request): Response
    {
        return SpreadsheetResponse::download(
            (new TeamsPeopleSpreadsheetSource(
                $event,
                $drahtController,
                SpreadsheetExportVariant::parse($request),
                ProgramSlugsFilter::parse($request),
                TeamNumbersFilter::parse($request),
            ))->document()
        );
    }

    public function sync(Request $request, Event $event, TeamSyncService $teamSyncService, DrahtController $drahtController)
    {
        $validated = $request->validate([
            'program' => 'required|string',
        ]);

        $program = ProgramCatalog::resolve($validated['program']);
        if (! $program) {
            return response()->json(['error' => 'Program not found'], 404);
        }

        $drahtPayload = $drahtController->fetchScheduleData($event);
        if (! $drahtPayload['ok']) {
            return response()->json(['error' => 'DRAHT data unavailable'], 422);
        }

        $programs = collect($drahtPayload['data']['programs'] ?? []);
        $drahtProgram = $programs->first(
            fn ($p) => (int) ($p['first_program'] ?? 0) === (int) $program->id
        ) ?? $programs->first(
            fn ($p) => strcasecmp((string) ($p['name'] ?? ''), (string) $program->name) === 0
        );

        if ($drahtProgram === null) {
            return response()->json(['error' => 'DRAHT program not found'], 422);
        }

        $drahtTeams = is_array($drahtProgram['teams'] ?? null) ? $drahtProgram['teams'] : [];

        try {
            $result = $teamSyncService->sync($event, $validated['program'], $drahtTeams);

            return response()->json($result);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Sync failed'], 422);
        }
    }

    public function destroy(Team $team)
    {
        try {
            $eventId = $team->event;
            $programId = $team->first_program;

            // Get plan before deleting team (for renumbering)
            $plan = Plan::where('event', $eventId)->first();

            $team->delete();

            // Renumber team_plan entries sequentially for this program after deletion
            if ($plan) {
                $this->renumberTeamPlanForProgram($plan->id, $eventId, $programId);
            }

            // Update attention status after deleting team
            app(EventAttentionService::class)->updateEventAttentionStatus($eventId);

            return response()->json(['message' => 'Team deleted successfully']);
        } catch (\Exception $e) {
            Log::error('Error deleting team', [
                'team_id' => $team->id,
                'error' => $e->getMessage()
            ]);
            return response()->json(['error' => 'Failed to delete team'], 500);
        }
    }

    /**
     * Attach jury_lane from generated plan activities (keyed on team_number_plan, not DRAHT).
     */
    private function attachJuryLanes($teams, int $planId, int $firstProgramId): void
    {
        $assignments = app(TeamJuryAssignmentService::class)->assignmentsForProgram($planId, $firstProgramId);

        foreach ($teams as $team) {
            $planNo = (int) ($team->team_number_plan ?? 0);
            $team->jury_lane = ($planNo > 0 && isset($assignments[$planNo]))
                ? $assignments[$planNo]
                : null;
        }
    }

    /**
     * Renumber team_plan entries sequentially (1, 2, 3...) for a given plan and program
     * Preserves room assignments and noshow status
     */
    private function renumberTeamPlanForProgram($planId, $eventId, $programId)
    {
        // Get all teams for this event and program
        $teams = Team::where('event', $eventId)
            ->where('first_program', $programId)
            ->get();

        if ($teams->isEmpty()) {
            return; // No teams to renumber
        }

        // Get existing team_plan entries for these teams, ordered by current team_number_plan
        $teamPlanEntries = TeamPlan::where('plan', $planId)
            ->whereIn('team', $teams->pluck('id'))
            ->orderBy('team_number_plan')
            ->get();

        if ($teamPlanEntries->isEmpty()) {
            return; // No team_plan entries to renumber
        }

        // Renumber sequentially starting from 1, preserving room and noshow
        DB::transaction(function () use ($teamPlanEntries, $planId) {
            foreach ($teamPlanEntries as $index => $entry) {
                TeamPlan::where('team', $entry->team)
                    ->where('plan', $planId)
                    ->update(['team_number_plan' => $index + 1]);
            }
            app(StagePresentationPlanSync::class)->applyToPlan((int) $planId);
        });

        Log::info("Renumbered team_plan entries for plan $planId, program $programId - new sequential order 1-" . count($teamPlanEntries));
    }

    public function publicLanes(Request $request, Event $event, PublicScheduleAccess $access)
    {
        // The half day of a team is part of the schedule, so guests get it under the same rule as the schedule slides.
        $halfDays = $access->allowsOnScreen($request, $event) ? $this->exploreHalfDays((int) $event->id) : [];

        $rows = Team::query()
            ->where('team.event', $event->id)
            ->join('m_first_program', 'm_first_program.id', '=', 'team.first_program')
            ->orderBy('m_first_program.sequence')
            ->orderBy('m_first_program.id')
            ->orderBy('team.name')
            ->get([
                'team.id',
                'team.first_program',
                'team.team_number_hot',
                'team.name',
                'team.organization',
                'team.location',
                'm_first_program.display_name',
                'm_first_program.name as program_name',
            ]);

        $lanes = [];
        foreach ($rows as $row) {
            $programId = (int) $row->first_program;
            if (! isset($lanes[$programId])) {
                $lanes[$programId] = [
                    'program_id' => $programId,
                    'name' => (string) ($row->display_name ?: $row->program_name),
                    'teams' => [],
                ];
            }
            $lanes[$programId]['teams'][] = [
                'ref' => $row->team_number_hot ? (string) $row->team_number_hot : null,
                'name' => $row->name,
                'organization' => $row->organization,
                'location' => $row->location,
                'explore_group' => $programId === FirstProgram::EXPLORE->value ? ($halfDays[(int) $row->id] ?? null) : null,
            ];
        }

        return response()->json(['lanes' => array_values($lanes)]);
    }

    /**
     * Team id => 1 (morning) or 2 (afternoon); empty unless both Explore groups have teams.
     * Reads the two counts itself: loading PlanParameter cleans up plan data, which a public GET must not do.
     *
     * @return array<int, int>
     */
    private function exploreHalfDays(int $eventId): array
    {
        $planId = DB::table('plan')->where('event', $eventId)->min('id');
        if ($planId === null) {
            return [];
        }

        $counts = DB::table('m_parameter')
            ->leftJoin('plan_param_value', function ($join) use ($planId) {
                $join->on('plan_param_value.parameter', '=', 'm_parameter.id')->where('plan_param_value.plan', $planId);
            })
            ->whereIn('m_parameter.name', ['e1_teams', 'e2_teams'])
            ->get(['m_parameter.name', 'm_parameter.value', 'plan_param_value.set_value'])
            ->mapWithKeys(fn ($row) => [$row->name => (int) ($row->set_value ?? $row->value)]);
        $morning = $counts['e1_teams'] ?? 0;
        $afternoon = $counts['e2_teams'] ?? 0;
        if ($morning < 1 || $afternoon < 1) {
            return [];
        }

        return DB::table('team_plan')
            ->where('plan', $planId)
            ->whereBetween('team_number_plan', [1, $morning + $afternoon])
            ->pluck('team_number_plan', 'team')
            ->map(fn ($number) => (int) $number <= $morning ? 1 : 2)
            ->all();
    }
}
