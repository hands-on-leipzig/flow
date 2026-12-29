<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\RoundAutoRelease;
use App\Services\RoundProgressService;
use App\Support\ProgramCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class ContaoController extends Controller
{
    /** The semi-final is never made public: its results belong to the award ceremony. */
    private const PUBLIC_ROUNDS = ['vr1', 'vr2', 'vr3', 'vf'];

    private const PUBLIC_SCORE_URL = 'https://evaluation.hands-on-technology.org/de/score/';

    public function __construct(
        private RoundAutoRelease $autoRelease,
        private RoundProgressService $progress,
    ) {}

    /**
     * Links to the Contao results of Explore and Challenge.
     * Only tournaments whose score Contao itself has published.
     */
    public function resultLinks(int $eventId): JsonResponse
    {
        $event = Event::find($eventId);
        if (! $event) {
            return response()->json(['error' => 'Veranstaltung nicht gefunden'], 404);
        }

        $links = [];
        foreach ([FirstProgram::EXPLORE, FirstProgram::CHALLENGE] as $program) {
            $contaoId = ProgramCatalog::contaoId($event, $program->value);
            if (! $contaoId) {
                continue;
            }
            try {
                $tournament = DB::connection('contao')
                    ->table('hot_tournament')
                    ->where('region', $contaoId)
                    ->first(['id', 'alias']);
                if (! $tournament || ! $tournament->alias) {
                    continue;
                }
                $published = DB::connection('contao')
                    ->table('hot_score')
                    ->where('pid', $tournament->id)
                    ->where('is_published', 1)
                    ->exists();
            } catch (Exception $e) {
                Log::warning("Contao results link for event {$eventId}: ".$e->getMessage());

                continue;
            }
            if ($published) {
                $links[] = [
                    'first_program' => $program->value,
                    'url' => self::PUBLIC_SCORE_URL.rawurlencode((string) $tournament->alias),
                ];
            }
        }

        return response()->json(array_values(array_unique($links, SORT_REGULAR)));
    }

    /**
     * Get tournament scores for an event
     */
    public function getScore(Request $request): JsonResponse
    {
        try {
            $eventId = $request->input('event_id');

            if (!$eventId) {
                return response()->json(['error' => 'event_id parameter is required'], 400);
            }

            $tournamentId = $this->getTournamentId($eventId);

            if (!$tournamentId) {
                return response()->json(['error' => "No Contao ID found for event {$eventId}."], 404);
            }

            // Test: does the contao tournament exist?
            $tournamentExists = DB::connection('contao')
                ->table('hot_tournament')
                ->where('region', $tournamentId)
                ->exists();

            if (!$tournamentExists) {
                return response()->json(['error' => "No tournament found for region {$tournamentId} for event {$eventId} in Contao database"], 404);
            }

            $roundShowSetting = $this->getRoundsToShow(Event::findOrFail($eventId));

            // Get tournament data
            $tournament = DB::connection('contao')
                ->table('hot_tournament')
                ->where('region', $tournamentId)
                ->first();

            if (!$tournament) {
                return response()->json(['error' => "No tournament found for region {$tournamentId} in Contao database"], 404);
            }

            $results = [
                "id" => $tournament->id,
                "name" => $tournament->name,
                "rounds" => [],
                // Points of the other rounds are 0 below, which must not be taken for a score.
                "released" => array_keys(array_filter((array) $roundShowSetting)),
            ];

            // Determine which rounds to show
            $roundsToShow = [];
            if ($roundShowSetting->vr1 || $roundShowSetting->vr2 || $roundShowSetting->vr3) {
                $roundsToShow[] = "VR";
            }
            if ($roundShowSetting->vf) $roundsToShow[] = "VF";

            // Get scores for each round
            foreach ($roundsToShow as $round) {
                $this->getScoresForRound($round, $tournamentId, $results);
            }

            // Apply round visibility settings for VR rounds
            if (isset($results["rounds"]["VR"])) {
                foreach ($results["rounds"]["VR"] as $teamId => $roundData) {
                    if (!$roundShowSetting->vr1 && isset($roundData["scores"][0])) {
                        $results["rounds"]["VR"][$teamId]["scores"][0]["points"] = 0;
                    }
                    if (!$roundShowSetting->vr2 && isset($roundData["scores"][1])) {
                        $results["rounds"]["VR"][$teamId]["scores"][1]["points"] = 0;
                    }
                    if (!$roundShowSetting->vr3 && isset($roundData["scores"][2])) {
                        $results["rounds"]["VR"][$teamId]["scores"][2]["points"] = 0;
                    }
                }
            }

            return response()->json($results);

        } catch (Exception $e) {
            Log::error('Contao getScore error: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to retrieve scores from Contao.'], 500);
        }
    }

    /**
     * Get scores for a specific round
     * @param string $round Round type (e.g., 'VR', 'VF', 'HF')
     * @param int $tournamentId Tournament region ID
     * @param array &$results Reference to results array to populate
     */
    private function getScoresForRound(string $round, int $tournamentId, array &$results): void
    {
        $scores = DB::connection('contao')
            ->table('hot_round as r')
            ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
            ->join('hot_match as m', 'm.round', '=', 'r.id')
            ->join('hot_assessment as a', 'a.matchx', '=', 'm.id')
            ->join('hot_teams as te', 'a.team', '=', 'te.id')
            ->where('t.region', $tournamentId)
            ->where('r.type', $round)
            ->where('a.confirmed_team', '1')
            ->where('a.confirmed_referee', '1')
            ->orderBy('a.crdate', 'asc')
            ->select('te.team_name as name', 'te.id as id', 'a.points as points', 'r.matches as num_matches')
            ->get();

        if (!$scores) {
            return;
        }

        $maxPoints = [];

        foreach ($scores as $score) {
            $teamId = $score->id;

            if (!isset($maxPoints[$teamId])) {
                $maxPoints[$teamId] = 0;
            }
            if ($score->points > $maxPoints[$teamId]) {
                $maxPoints[$teamId] = $score->points;
            }

            $results["rounds"][$round][$teamId]["scores"][] = [
                "points" => $score->points,
                "highlight" => false,
            ];

            $results["rounds"][$round][$teamId]["name"] = $score->name;
        }
    }

    /**
     * Released rounds: 1 = public, null = not public yet, 0 = hidden by hand.
     * Finished rounds are released here if the event has the automatic release on.
     *
     * @param  array<string, array{done: int|null, total: int}>|null  $progress  already loaded numbers
     */
    private function getRoundsToShow(Event $event, ?array $progress = null): object
    {
        $stored = DB::table('contao_public_rounds')->where('event_id', $event->id)->first(self::PUBLIC_ROUNDS);
        $rounds = $stored ? (array) $stored : array_fill_keys(self::PUBLIC_ROUNDS, null);

        foreach ($this->autoRelease->challenge($event, $progress) as $round) {
            if ($rounds[$round] !== null) {
                continue;
            }
            DB::table('contao_public_rounds')->insertOrIgnore(
                ['event_id' => $event->id] + array_fill_keys(self::PUBLIC_ROUNDS, null),
            );
            // Only if still untouched: a click in the Cockpit at the same moment wins.
            DB::table('contao_public_rounds')->where('event_id', $event->id)->whereNull($round)->update([$round => 1]);
            $rounds[$round] = 1;
        }

        return (object) $rounds;
    }

    public function getRoundsToShowEndpoint(Request $request, $eventId): JsonResponse
    {
        $event = Event::find($eventId);
        if (!$event) {
            return response()->json(['error' => "No Contao ID found for event {$eventId}."], 404);
        }
        $progress = $this->progress->challenge($event);

        return response()->json((array) $this->getRoundsToShow($event, $progress) + ['progress' => (object) $progress]);
    }

    public function saveRoundsToShow(Request $request, $eventId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'vr1' => 'nullable|boolean',
                'vr2' => 'nullable|boolean',
                'vr3' => 'nullable|boolean',
                'vf' => 'nullable|boolean',
            ]);

            // Sicherstellen, dass das Event existiert
            $exists = DB::table('event')->where('id', $eventId)->exists();
            if (!$exists) {
                return response()->json(['error' => 'Event not found'], 404);
            }

            // Only the rounds sent change; the others stay open for the automatic release.
            // 0 = hidden by hand, the automatic release leaves it alone.
            $payload = array_map(fn ($value) => $value === null ? null : (int) $value, $validated);
            DB::transaction(function () use ($eventId, $payload) {
                DB::table('contao_public_rounds')->insertOrIgnore(
                    ['event_id' => $eventId] + array_fill_keys(self::PUBLIC_ROUNDS, null),
                );
                if ($payload !== []) {
                    DB::table('contao_public_rounds')->where('event_id', $eventId)->update($payload);
                }
            });

            return response()->json(['status' => 'ok', 'values' => $payload]);
        } catch (Exception $e) {
            Log::error('Contao saveRoundsToShow error: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to save rounds_to_show'], 500);
        }
    }

    private function getMatchups($round, $tournamentId)
    {
        return DB::connection('contao')
            ->table('hot_round as r')
            ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
            ->join('hot_match as m', 'm.round', '=', 'r.id')
            ->join('hot_teams as ta', 'm.team_a', '=', 'ta.id')
            ->join('hot_teams as tb', 'm.team_b', '=', 'tb.id')
            ->where('t.region', $tournamentId)
            ->where('r.type', $round)
            ->select('ta.team_name as aname', 'ta.dolibarrId as adbid', 'ta.team_id as aid', 'tb.team_name as bname', 'tb.dolibarrId as bdbid', 'tb.team_id as bid')
            ->orderBy('m.id', 'asc')
            ->get();
    }

    private function findTeamByHotId($hotId, $eventId)
    {
        return DB::table('team')
            ->join('team_plan as tp', 'team.id', '=', 'tp.team')
            ->where('team.event', $eventId)
            ->where('team.team_number_hot', $hotId)
            ->where('team.first_program', 3) // Challenge (TODO: nicht hardcoden!)
            ->select('tp.team_number_plan as id')
            ->firstOrFail();
    }

    private function roundToCode($round)
    {
        return match ($round) {
            'vr1' => 'r_round_1',
            'vr2' => 'r_round_2',
            'vr3' => 'r_round_3',
            'af' => 'r_final_16',
            'vf' => 'r_final_8',
            'hf' => 'r_final_4',
            'f' => 'r_final_2',
            default => throw new Exception("Unknown round type: {$round}"),
        };
    }

    // match: true -> RG matches, false -> RG check
    private function loadFinalActivities($eventId, $round, $match = true)
    {
        $detailCode = $this->roundToCode($round);
        $activityCode = $match ? 'r_match' : 'r_check';

        return DB::table('activity', 'a')
            ->join('activity_group as ag', 'a.activity_group', '=', 'ag.id')
            ->join('m_activity_type_detail as agtd', 'ag.activity_type_detail', '=', 'agtd.id')
            ->join('m_activity_type_detail as atd', 'a.activity_type_detail', '=', 'atd.id')
            ->join('plan as p', 'ag.plan', '=', 'p.id')
            ->where('atd.code', $activityCode)
            ->where('agtd.code', $detailCode)
            ->where('p.event', $eventId)
            ->select('a.id', 'atd.code')
            ->get();
    }

    private function writeTeamsNamesToSchedule($eventId, $activities, $matchups): void
    {
        for ($i = 0; $i < count($activities); $i++) {
            if ($i >= count($matchups)) {
                break;
            }
            $matchup = $matchups[$i];
            $activity = $activities[$i];

            $teamA = null;
            $teamB = null;
            try {
                $teamA = $this->findTeamByHotId($matchup->aid, $eventId);
            } catch (Exception $e) {
                Log::warning("Failed to find team for HOT ID {$matchup->aid} for event {$eventId}: " . $e->getMessage());
            }
            try {
                $teamB = $this->findTeamByHotId($matchup->bid, $eventId);
            } catch (Exception $e) {
                Log::warning("Failed to find team for HOT ID {$matchup->bid} for event {$eventId}: " . $e->getMessage());
            }

            if (isset($teamA->id) && $teamA->id > 0 && isset($teamB->id) && $teamB->id > 0) {
                Log::info("Inserting teams into activity {$activity->id}: Team A {$matchup->aid} -> {$teamA->id}, Team B {$matchup->bid} -> {$teamB->id}");
                DB::table('activity')
                    ->where('id', $activity->id)
                    ->update([
                        'table_1_team' => $teamA?->id,
                        'table_2_team' => $teamB?->id,
                    ]);
            }
        }
    }

    private function writeMatchupsToSchedule($round, $tournamentId, $eventId)
    {
        $matchups = $this->getMatchups($round, $tournamentId);
        $activities = $this->loadFinalActivities($eventId, $round, true);

        if (count($activities) != count($matchups) || count($activities) == 0 || count($matchups) == 0) {
            Log::warning("Mismatch between number of activities and matchups for round {$round}: " . count($activities) . " activities vs " . count($matchups) . " matchups. Nothing will be done");
            return ['status' => 'error', 'message' => "Mismatch between number of activities and matchups for round {$round}: " . count($activities) . " activities vs " . count($matchups) . " matchups. Nothing will be done"];
        }

        $this->writeTeamsNamesToSchedule($eventId, $activities, $matchups);

        // Robot Check
        $checkActivities = $this->loadFinalActivities($eventId, $round, false);
        if (count($checkActivities) == count($matchups) && count($checkActivities) > 0) {
            Log::info("Also writing robot check activities for round {$round}");
            $this->writeTeamsNamesToSchedule($eventId, $checkActivities, $matchups);
        }

        return ['status' => 'ok', 'message' => "Matchups for round {$round} written to schedule"];
    }

    public function writeRoundsEndpoint(Request $request)
    {
        $round = $request->query('round');
        $eventId = (int) $request->query('event');
        $tournamentId = $this->getTournamentId($eventId);

        Log::info("writeRoundsEndpoint called with round={$round}, eventId={$eventId}}, tournamentId={$tournamentId}");

        try {
            return $this->writeMatchupsToSchedule($round, $tournamentId, $eventId);
        } catch (Exception $e) {
            Log::error('Error in writeRoundsEndpoint: ' . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Failed to write rounds to schedule', 'error' => $e->getMessage(), 'file' => $e->getFile(), 'code' => $e->getCode(), 'trace' => $e->getTraceAsString()], 500);
        }
    }
    /**
     * Get tournament ID for an event
     */
    private function getTournamentId($eventId)
    {
        // Get the event and check for Contao IDs
        $event = Event::find($eventId);

        if (! $event) {
            return null;
        }

        return \App\Support\ProgramCatalog::contaoId($event) ?: $eventId;
    }

    /**
     * Test Contao database connection
     */
    public function testConnection(): JsonResponse
    {
        try {
            $result = DB::connection('contao')->select('SELECT 1 as test');
            return response()->json([
                'status' => 'success',
                'message' => 'Contao database connection is working',
                'test_result' => $result[0]->test ?? null
            ]);
        } catch (Exception $e) {
            Log::error('Contao connection test failed: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Contao database connection failed',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
