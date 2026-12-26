<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\BriefingsService;
use Illuminate\Http\JsonResponse;

class PlanBriefingsController extends Controller
{
    public function __construct(private BriefingsService $briefings) {}

    public function show(int $planId): JsonResponse
    {
        Plan::findOrFail($planId);

        return response()->json($this->briefings->forPlan($planId));
    }
}
