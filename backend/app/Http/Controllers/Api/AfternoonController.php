<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Models\ExtraBlock;
use App\Models\Plan;
use App\Services\AfternoonBlockOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AfternoonController extends Controller
{
    public function __construct(private AfternoonBlockOrderService $afternoonBlocks)
    {
    }

    public function blocks(int $planId): JsonResponse
    {
        Plan::findOrFail($planId);

        return response()->json([
            'blocks' => $this->afternoonBlocks->resolvedBlocks($planId)->values(),
        ]);
    }

    public function updateOrder(Request $request, int $planId): JsonResponse
    {
        $data = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $blocks = $this->afternoonBlocks->saveOrder($planId, $data['ids']);

        return response()->json(['blocks' => $blocks->values()]);
    }

    /** The plan's own Nachmittag block, or the defaults when none was saved yet. */
    public function ownBlock(int $planId): JsonResponse
    {
        Plan::findOrFail($planId);

        $block = ExtraBlock::query()->where('plan', $planId)->where('type', 'afternoon')->first();

        return response()->json(['block' => $this->present($block)]);
    }

    /** Saves only. The client starts the full generation, as it does after a new order. */
    public function updateOwnBlock(Request $request, int $planId): JsonResponse
    {
        $data = $request->validate([
            'active' => 'required|boolean',
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'link' => 'nullable|string|max:255',
            'first_program' => ['required', 'integer', Rule::in([
                FirstProgram::JOINT->value,
                FirstProgram::CHALLENGE->value,
                FirstProgram::FUTURE_8->value,
            ])],
            'buffer_before' => 'required|integer|min:0|max:480|multiple_of:5',
            'duration' => 'required|integer|min:5|max:480|multiple_of:5',
            'buffer_after' => 'required|integer|min:0|max:480|multiple_of:5',
            'public_time' => 'required|boolean',
        ]);

        $block = DB::transaction(function () use ($planId, $data) {
            // Plan row lock: there is at most one own block per plan.
            Plan::query()->lockForUpdate()->findOrFail($planId);

            return ExtraBlock::updateOrCreate(['plan' => $planId, 'type' => 'afternoon'], $data);
        });

        return response()->json(['block' => $this->present($block)]);
    }

    /** @return array<string, mixed> */
    private function present(?ExtraBlock $block): array
    {
        return [
            'active' => (bool) ($block->active ?? false),
            'name' => $block->name ?? null,
            'description' => $block->description ?? null,
            'link' => $block->link ?? null,
            'first_program' => (int) ($block->first_program ?? FirstProgram::JOINT->value),
            'buffer_before' => (int) ($block->buffer_before ?? 5),
            'duration' => (int) ($block->duration ?? 5),
            'buffer_after' => (int) ($block->buffer_after ?? 5),
            'public_time' => (bool) ($block->public_time ?? false),
        ];
    }
}
