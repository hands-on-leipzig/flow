<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Print\MatchPlanScoreAssembler;
use App\Services\ActivityFetcherService;
use App\Support\OverviewPlanStyle;
use App\Support\ProgramCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanExportController extends Controller
{
    public function __construct(
        private ActivityFetcherService $activityFetcher
    ) {}

    /**
     * Get match teams for a specific plan and round
     * Returns matches with team information for displaying in match plan modal
     */
    public function matchTeams(int $planId, int $round)
    {
        // Validate round (0 = Testrunde, 1-3 = Vorrunde 1-3)
        if ($round < 0 || $round > 3) {
            return response()->json(['error' => 'Ungültige Runde'], 400);
        }

        // Challenge matches for this plan and round (Future 8+ shares the table), ordered by match_no
        $matches = DB::table('match')
            ->where('match.plan', $planId)
            ->where('match.first_program', FirstProgram::CHALLENGE->value)
            ->where('match.round', $round)
            ->orderBy('match.match_no')
            ->get();

        // Get team_plan entries for Challenge teams (first_program = 3) to map team_number_plan to team IDs
        $teamPlanMap = DB::table('team_plan')
            ->join('team', 'team_plan.team', '=', 'team.id')
            ->where('team_plan.plan', $planId)
            ->where('team.first_program', 3) // Challenge only
            ->select(
                'team_plan.team_number_plan',
                'team.id as team_id',
                'team.name as team_name',
                'team.team_number_hot',
                'team_plan.noshow'
            )
            ->get()
            ->keyBy('team_number_plan');

        // Same slot rules as the PDF: 0 → Freier Slot, unassigned slot → Fehlendes Team
        $matchData = [];
        foreach ($matches as $match) {
            $matchData[] = [
                'match_no' => $match->match_no,
                'team_1' => MatchPlanScoreAssembler::teamFromMap($teamPlanMap, (int) $match->table_1_team),
                'team_2' => MatchPlanScoreAssembler::teamFromMap($teamPlanMap, (int) $match->table_2_team),
            ];
        }

        return response()->json(['matches' => $matchData]);
    }

    /**
     * Prüft, ob alle relevanten Daten konsistent und vollständig sind.
     *
     * @param  int  $planId
     * @return \Illuminate\Http\JsonResponse
     */
    public function dataReadiness(int $eventId)
    {
        $event = Event::findOrFail($eventId);
        $event->loadMissing('programs');

        $hasExplore = ProgramCatalog::hasExplore($event);
        $hasChallenge = ProgramCatalog::hasChallenge($event);
        $hasFuture = ProgramCatalog::hasFuture($event);

        $programIds = $event->programs
            ->pluck('first_program')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $staffingSync = app(\App\Services\StaffingSyncService::class);

        $plan = DB::table('plan')->where('event', $eventId)->first();
        if (! $plan) {
            return response()->json([
                // Unattached programs are ok (no box to warn about).
                'explore_teams_ok' => ! $hasExplore,
                'challenge_teams_ok' => ! $hasChallenge,
                'future_8_teams_ok' => ! $hasFuture,
                'room_mapping_ok' => false,
                'staffing_ok' => true,
                'staffing_summary' => $staffingSync->summaryByScope((int) $eventId, $programIds),
                'open_positions' => $staffingSync->openPositionsByScope((int) $eventId, $programIds),
                'room_mapping_details' => [
                    'activities_ok' => false,
                    'teams_ok' => false,
                ],
            ]);
        }

        // Geplante vs. angemeldete Teams prüfen (nur angehängte Programme) ---

        $paramIds = DB::table('m_parameter')
            ->whereIn('name', ['c_teams', 'e_teams', 'f8_teams'])
            ->pluck('id', 'name');

        $values = DB::table('plan_param_value')
            ->where('plan', $plan->id)
            ->whereIn('parameter', $paramIds->values())
            ->pluck('set_value', 'parameter')
            ->map(fn ($v) => (int) $v);

        $plannedChallengeTeams = $values[$paramIds['c_teams'] ?? null] ?? 0;
        $plannedExploreTeams = $values[$paramIds['e_teams'] ?? null] ?? 0;
        $plannedFutureTeams = $values[$paramIds['f8_teams'] ?? null] ?? 0;

        $drahtController = app(DrahtController::class);
        $response = $drahtController->show($event);
        $drahtData = $response->getData(true);

        $drahtPrograms = collect($drahtData['programs'] ?? []);
        $countFor = function (callable $match) use ($drahtPrograms): int {
            $row = $drahtPrograms->first($match);
            $teams = $row['teams'] ?? [];

            return is_array($teams) ? count($teams) : 0;
        };

        $registeredExploreTeams = $countFor(
            fn ($p) => strcasecmp((string) ($p['name'] ?? ''), ProgramCatalog::EXPLORE) === 0
        );
        $registeredChallengeTeams = $countFor(
            fn ($p) => strcasecmp((string) ($p['name'] ?? ''), ProgramCatalog::CHALLENGE) === 0
        );
        $registeredFutureTeams = $countFor(
            fn ($p) => ProgramCatalog::isFuture($p['name'] ?? null)
        );

        $exploreTeamsOk = $hasExplore
            ? ($plannedExploreTeams === $registeredExploreTeams)
            : true;
        $challengeTeamsOk = $hasChallenge
            ? ($plannedChallengeTeams === $registeredChallengeTeams)
            : true;
        $futureTeamsOk = $hasFuture
            ? ($plannedFutureTeams === $registeredFutureTeams)
            : true;

        // Raum-Mapping prüfen ---
        $planRoomTypeController = app(PlanRoomTypeController::class);
        $unmappedResponse = $planRoomTypeController->unmappedRoomTypes($plan->id);
        $unmappedList = $unmappedResponse->getData(true);

        // Wenn kein RoomType ohne Mapping gefunden → alles gut
        $hasUnmappedRooms = ! empty($unmappedList);

        // --- Team-Mapping prüfen (every attached program) ---
        $teamController = app(TeamController::class);

        $allTeamsHaveRooms = true;
        foreach ($event->programs as $program) {
            $request = new Request;
            $request->query->set('program', (string) $program->first_program);
            $response = $teamController->index($request, $event);
            $data = $response->getData(true);
            $teams = is_array($data) && ! isset($data['teams'])
                ? collect($data)
                : collect($data['teams'] ?? []);

            $withoutRoom = $teams->whereNull('room')->count();
            $allTeamsHaveRooms = $allTeamsHaveRooms && ($teams->isEmpty() || $withoutRoom === 0);
        }

        // --- Ergebnis zusammensetzen ---
        $result = [
            'explore_teams_ok' => $exploreTeamsOk,
            'challenge_teams_ok' => $challengeTeamsOk,
            'future_8_teams_ok' => $futureTeamsOk,
            'room_mapping_ok' => ! $hasUnmappedRooms && $allTeamsHaveRooms,
            'staffing_ok' => $staffingSync->staffingOk((int) $eventId),
            'staffing_summary' => $staffingSync->summaryByScope((int) $eventId, $programIds),
            'open_positions' => $staffingSync->openPositionsByScope((int) $eventId, $programIds),
            'room_mapping_details' => [
                'activities_ok' => ! $hasUnmappedRooms,
                'teams_ok' => $allTeamsHaveRooms,
            ],
        ];

        return response()->json($result);
    }

    /**
     * Get event overview data for both PDF and HTML rendering.
     *
     * @param  list<int>  $roles
     * @param  list<string>  $alsoAtdCodes
     */
    public function getEventOverviewData(int $planId, array $roles = [6, 10, 14], bool $isPdf = true, array $alsoAtdCodes = []): array
    {
        // Get activities using specified roles
        $activities = $this->activityFetcher->fetchActivities(
            plan: $planId,
            roles: $roles,
            includeGroupMeta: true,
            freeBlocks: true,
            alsoAtdCodes: $alsoAtdCodes,
        );

        if ($activities->isEmpty()) {
            throw new \Exception('No activities found for this plan');
        }

        // Group activities by activity_group_id to ensure each group appears as separate block
        $groupedActivities = $activities->groupBy('activity_group_id');

        $eventOverview = [];

        foreach ($groupedActivities as $groupId => $groupActivities) {
            $startTimes = $groupActivities->pluck('start_time')->map(function ($time) {
                return Carbon::parse($time);
            });
            $endTimes = $groupActivities->pluck('end_time')->map(function ($time) {
                return Carbon::parse($time);
            });

            $earliestStart = $startTimes->min();
            $latestEnd = $endTimes->max();

            // Get group metadata from first activity
            $firstActivity = $groupActivities->first();

            $eventOverview[] = [
                'group_id' => $groupId,
                'group_name' => $firstActivity->group_atd_name ?? 'Unknown Group',
                'group_description' => $firstActivity->group_description ?? '',
                'group_first_program_id' => $firstActivity->group_first_program_id ?? null,
                'group_overview_plan_column' => $firstActivity->group_overview_plan_column ?? null,
                'earliest_start' => $earliestStart,
                'latest_end' => $latestEnd,
                'duration_minutes' => $earliestStart->diffInMinutes($latestEnd),
                'activity_count' => $groupActivities->count(),
            ];
        }

        // Sort by earliest start time
        usort($eventOverview, function ($a, $b) {
            return $a['earliest_start']->timestamp - $b['earliest_start']->timestamp;
        });

        // Manual assignment of free blocks to program-specific columns
        foreach ($eventOverview as &$event) {
            $hasFreeBlock = $activities->where('activity_group_id', $event['group_id'])
                ->contains(function ($a) {
                    return isset($a->extra_block_id) && $a->extra_block_id !== null &&
                           (($a->extra_block_type ?? null) === 'free');
                });

            if ($hasFreeBlock && ($event['group_overview_plan_column'] === 'Allgemein' || $event['group_overview_plan_column'] === null)) {
                $programId = (int) ($event['group_first_program_id'] ?? 0);
                $event['group_overview_plan_column'] = OverviewPlanStyle::allgemeinColumn($programId) ?? 'Allgemein';
            }
        }
        unset($event); // Clear the reference

        // Pre-assign activities to their correct columns
        foreach ($eventOverview as &$event) {
            $event['assigned_column'] = $event['group_overview_plan_column'] ?? 'Allgemein';

            // Normalize legacy naming to keep header/data column matching stable.
            if ($event['assigned_column'] === 'Live-Challenge') {
                $event['assigned_column'] = 'Live Challenge';
            }

            // Handle empty strings as well as null
            if (empty($event['assigned_column'])) {
                $event['assigned_column'] = 'Allgemein';
            }

            // Joint Allgemein stays plain; program-specific Allgemein uses 2/3/4 (not raw first_program id).
            if ($event['assigned_column'] === 'Allgemein') {
                $program = (int) ($event['group_first_program_id'] ?? 0);
                $event['assigned_column'] = OverviewPlanStyle::allgemeinColumn($program) ?? 'Allgemein';
            }
        }
        unset($event); // Clear the reference

        // Get unique assigned columns for sorting
        $columnNames = collect($eventOverview)
            ->pluck('assigned_column')
            ->unique()
            ->sortBy(function ($columnName) {
                return OverviewPlanStyle::columnOrder()[$columnName] ?? 999;
            })
            ->values()
            ->toArray();

        // Group by day for display
        $eventsByDay = [];
        foreach ($eventOverview as $event) {
            $dayKey = $event['earliest_start']->format('Y-m-d');
            if (! isset($eventsByDay[$dayKey])) {
                $eventsByDay[$dayKey] = [
                    'date' => $event['earliest_start'],
                    'events' => [],
                ];
            }
            $eventsByDay[$dayKey]['events'][] = $event;
        }

        if ($isPdf) {
            // PDF: Calculate global time range for all days (consistent rows)
            $globalEarliestHour = null;
            $globalLatestHour = null;

            // First pass: calculate global time range
            foreach ($eventsByDay as $dayKey => $dayData) {
                $allEvents = collect($dayData['events']);
                $earliestStart = $allEvents->min('earliest_start');
                $latestEnd = $allEvents->max('latest_end');

                // Find earliest and latest hours for this day
                $dayEarliestHour = $earliestStart->hour;
                $dayLatestHour = $latestEnd->hour;
                // Round up to the next 10-minute slot instead of the next hour
                $latestMinutes = $latestEnd->minute;
                if ($latestMinutes > 0) {
                    // Round up to next 10-minute boundary
                    $roundedMinutes = ceil($latestMinutes / 10) * 10;
                    if ($roundedMinutes >= 60) {
                        $dayLatestHour++;
                        $roundedMinutes = 0;
                    }
                }

                // Update global min/max hours
                if ($globalEarliestHour === null || $dayEarliestHour < $globalEarliestHour) {
                    $globalEarliestHour = $dayEarliestHour;
                }
                if ($globalLatestHour === null || $dayLatestHour > $globalLatestHour) {
                    $globalLatestHour = $dayLatestHour;
                }
            }

            // Create 10-minute grid from global earliest hour to actual latest end time
            $startTime = \Carbon\Carbon::createFromTime($globalEarliestHour, 0, 0);

            // Find the actual latest end time across all days
            $actualLatestEnd = null;
            foreach ($eventsByDay as $dayData) {
                $allEvents = collect($dayData['events']);
                $latestEnd = $allEvents->max('latest_end');
                if ($actualLatestEnd === null || $latestEnd->gt($actualLatestEnd)) {
                    $actualLatestEnd = $latestEnd;
                }
            }

            // Round up to x:50 to show complete last hour (6 rows)
            // Always stay in the same hour, never move to next hour
            $endMinutes = $actualLatestEnd->minute;
            $endHour = $actualLatestEnd->hour;
            $roundedMinutes = 50; // Always end at x:50 to show complete current hour
            $endTime = \Carbon\Carbon::createFromTime($endHour, $roundedMinutes, 0);

            // Generate all 10-minute slots
            $timeSlots = [];
            $current = $startTime->copy();
            while ($current->lte($endTime)) {
                $timeSlots[] = $current->copy();
                $current->addMinutes(10);
            }

            // Add timeSlots to each day for PDF
            foreach ($eventsByDay as $dayKey => &$dayData) {
                $dayData['timeSlots'] = $timeSlots;
            }
        } else {
            // Preview: Calculate per-day time ranges (compact, space-saving)
            $globalEarliestHour = null;
            $globalLatestHour = null;

            foreach ($eventsByDay as $dayKey => &$dayData) {
                $allEvents = collect($dayData['events']);
                $earliestStart = $allEvents->min('earliest_start');
                $latestEnd = $allEvents->max('latest_end');

                // Find earliest and latest hours for this day
                $dayEarliestHour = $earliestStart->hour;
                $dayLatestHour = $latestEnd->hour;
                // Round up to the next 10-minute slot instead of the next hour
                $latestMinutes = $latestEnd->minute;
                if ($latestMinutes > 0) {
                    // Round up to next 10-minute boundary
                    $roundedMinutes = ceil($latestMinutes / 10) * 10;
                    if ($roundedMinutes >= 60) {
                        $dayLatestHour++;
                        $roundedMinutes = 0;
                    }
                }

                // Update global min/max for return values
                if ($globalEarliestHour === null || $dayEarliestHour < $globalEarliestHour) {
                    $globalEarliestHour = $dayEarliestHour;
                }
                if ($globalLatestHour === null || $dayLatestHour > $globalLatestHour) {
                    $globalLatestHour = $dayLatestHour;
                }

                // Generate 10-minute slots for this day only
                $dayStartTime = \Carbon\Carbon::createFromTime($dayEarliestHour, 0, 0);

                // Round up to x:50 to show complete last hour (6 rows)
                // Always stay in the same hour, never move to next hour
                $latestMinutes = $latestEnd->minute;
                $latestHour = $latestEnd->hour;
                $roundedMinutes = 50; // Always end at x:50 to show complete current hour
                $dayEndTime = \Carbon\Carbon::createFromTime($latestHour, $roundedMinutes, 0);

                $dayTimeSlots = [];
                $current = $dayStartTime->copy();
                while ($current->lte($dayEndTime)) {
                    $dayTimeSlots[] = $current->copy();
                    $current->addMinutes(10);
                }

                // Add per-day timeSlots
                $dayData['timeSlots'] = $dayTimeSlots;
            }

            // For preview, we don't need a global timeSlots array
            $timeSlots = [];
        }

        // Check if this is a multi-day event
        $isMultiDay = count($eventsByDay) > 1;

        return [
            'eventsByDay' => $eventsByDay,
            'columnNames' => $columnNames,
            'isMultiDay' => $isMultiDay,
            'timeSlots' => $timeSlots,
            'globalEarliestHour' => $globalEarliestHour,
            'globalLatestHour' => $globalLatestHour,
            'startTime' => $isPdf ? $startTime : null,
            'endTime' => $isPdf ? $endTime : null,
        ];
    }
}
