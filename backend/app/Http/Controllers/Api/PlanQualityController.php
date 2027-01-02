<?php

namespace App\Http\Controllers\Api;

use App\Export\Admin\PlanQualitySpreadsheetSource;
use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Http\Controllers\Controller;
use App\Services\PlanQualityListService;
use App\Services\QualityEvaluatorService;
use App\Services\SeasonService;
use App\Support\ChallengeShapedParamMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PlanQualityController extends Controller
{
    public function __construct(
        private readonly QualityEvaluatorService $evaluator,
        private readonly PlanQualityListService $list,
    ) {}

    public function listEvents(Request $request): JsonResponse
    {
        $seasonId = $this->seasonId($request);

        return response()->json([
            'season_id' => $seasonId,
            'events' => $this->list->events($seasonId),
        ]);
    }

    /** The page sends its visible rows as "event_program" in their order, so filters and sorting live in one place. */
    public function spreadsheet(Request $request): Response
    {
        $available = [];
        foreach ($this->list->events($this->seasonId($request)) as $event) {
            foreach ($event['programs'] as $program) {
                $available[$event['event_id'].'_'.$program['first_program']] = ['event' => $event, 'program' => $program];
            }
        }
        $rows = [];
        foreach (array_unique(explode(',', $request->string('rows')->toString())) as $key) {
            if (isset($available[$key])) {
                $rows[] = $available[$key];
            }
        }

        return SpreadsheetResponse::download((new PlanQualitySpreadsheetSource($rows))->document());
    }

    public function evaluatePlan(Request $request, int $planId): JsonResponse
    {
        $validated = $request->validate([
            'first_program' => 'required|integer|in:3,8',
            'force' => 'sometimes|boolean',
        ]);

        $firstProgram = (int) $validated['first_program'];
        $force = (bool) ($validated['force'] ?? false);

        if (! ChallengeShapedParamMap::isSupported($firstProgram)) {
            return response()->json(['message' => 'first_program must be Challenge or Future 8+'], 422);
        }

        try {
            $qPlan = $this->evaluator->ensureEvaluatedForPlan($planId, $firstProgram, $force);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($qPlan);
    }

    private function seasonId(Request $request): int
    {
        return $request->integer('season') ?: SeasonService::currentSeasonId();
    }
}
