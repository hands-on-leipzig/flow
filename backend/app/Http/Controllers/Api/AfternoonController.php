<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Models\ExtraBlock;
use App\Models\Plan;
use App\Services\AfternoonBlockOrderService;
use App\Support\ExtraBlockActivityTypeCode;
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

    /**
     * The plan's own Nachmittag blocks by list row code, defaults where none was saved yet.
     * All of them, so switching between shared stage and separate rooms keeps the entries.
     */
    public function ownBlocks(int $planId): JsonResponse
    {
        Plan::findOrFail($planId);

        $saved = ExtraBlock::query()
            ->where('plan', $planId)
            ->where('type', 'afternoon')
            ->get()
            ->keyBy(fn (ExtraBlock $block) => $block->separate_rooms
                ? ExtraBlockActivityTypeCode::forAfternoon((int) $block->first_program)
                : ExtraBlockActivityTypeCode::AFTERNOON_SHARED);

        $blocks = [];
        foreach (ExtraBlockActivityTypeCode::allAfternoonCodes() as $code) {
            $blocks[$code] = $this->present($saved->get($code), $code);
        }

        return response()->json(['blocks' => $blocks]);
    }

    /** Saves only. The client starts the full generation, as it does after a new order. */
    public function updateOwnBlock(Request $request, int $planId, string $code): JsonResponse
    {
        abort_unless(in_array($code, ExtraBlockActivityTypeCode::allAfternoonCodes(), true), 404);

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

        $key = ['plan' => $planId, 'type' => 'afternoon', 'separate_rooms' => false];
        $fixedProgram = ExtraBlockActivityTypeCode::AFTERNOON_SEPARATE[$code] ?? null;
        if ($fixedProgram !== null) {
            // With separate rooms the list row is the program.
            $key['separate_rooms'] = true;
            $key['first_program'] = $data['first_program'] = $fixedProgram;
        }

        $block = DB::transaction(function () use ($planId, $key, $data) {
            // Plan row lock: there is at most one own block per list row.
            Plan::query()->lockForUpdate()->findOrFail($planId);

            return ExtraBlock::updateOrCreate($key, $data);
        });

        return response()->json(['block' => $this->present($block, $code)]);
    }

    /** @return array<string, mixed> */
    private function present(?ExtraBlock $block, string $code): array
    {
        return [
            'active' => (bool) ($block->active ?? false),
            'name' => $block->name ?? null,
            'description' => $block->description ?? null,
            'link' => $block->link ?? null,
            'first_program' => (int) ($block->first_program
                ?? ExtraBlockActivityTypeCode::AFTERNOON_SEPARATE[$code]
                ?? FirstProgram::JOINT->value),
            'buffer_before' => (int) ($block->buffer_before ?? 5),
            'duration' => (int) ($block->duration ?? 5),
            'buffer_after' => (int) ($block->buffer_after ?? 5),
            'public_time' => (bool) ($block->public_time ?? false),
        ];
    }
}
