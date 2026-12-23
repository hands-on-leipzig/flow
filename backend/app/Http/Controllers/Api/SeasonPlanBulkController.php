<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SeasonPlanBulkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SeasonPlanBulkController extends Controller
{
    public function __construct(
        private readonly SeasonPlanBulkService $bulk,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        try {
            return response()->json($this->bulk->summary($this->seasonId($request)));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    public function empty(Request $request): JsonResponse
    {
        $seasonId = $this->seasonId($request);
        set_time_limit(0);

        try {
            return response()->json($this->bulk->empty($seasonId));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    public function regenerate(Request $request): JsonResponse
    {
        $seasonId = $this->seasonId($request);
        set_time_limit(0);

        try {
            return response()->json($this->bulk->regenerate($seasonId, $request->user()?->id));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    /** Season picked in Wartung; no silent fallback to the newest season. */
    private function seasonId(Request $request): int
    {
        $validated = $request->validate([
            'season' => ['required', 'integer', 'min:1'],
        ]);

        return (int) $validated['season'];
    }
}
