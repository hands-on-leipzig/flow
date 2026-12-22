<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Models\MSupportedPlan;
use App\Http\Controllers\Controller;
use App\Models\MParameter;
use App\Models\MParameterCondition;
use App\Models\SupportedPlan;
use App\Support\Finale;
use App\Support\ProgramCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ParameterController extends Controller
{
    public function index()
    {
        $parameters = MParameter::all();
        return response()->json($parameters);
    }

    public function listConditions()
    {
        $conditions = MParameterCondition::all();
        return response()->json($conditions);
    }

    public function addCondition()
    {
        $condition = MParameterCondition::create();
        return response()->json($condition);
    }

    public function updateCondition(Request $request, $id)
    {
        $condition = MParameterCondition::findOrFail($id);

        $condition->update($request->only([
            'parameter',
            'if_parameter',
            'is',
            'value',
            'action',
        ]));

        return response()->json($condition);
    }

    public function deleteCondition($id)
    {
        MParameterCondition::destroy($id);
        return response()->json();
    }

    /**
     * Supported combinations for the selection on the schedule screen. Regular rows, plus the finale row
     * once per program (marked finale): Challenge and Future share the one finale plan.
     */
    public function listLanesOptions()
    {
        $row = fn (MSupportedPlan $option, int $program, bool $finale) => [
            'first_program' => $program,
            'teams' => $option->teams,
            'lanes' => $option->lanes,
            'tables' => $option->tables,
            'game_rounds' => $option->game_rounds,
            'note' => $option->note,
            'alert_level' => $option->alert_level ?? 0,
            'recommended' => $option->alert_level === 1, // alert_level 1 = recommended
            'suggested' => $option->alert_level === 1, // alert_level 1 = suggested
            'finale' => $finale,
        ];

        $regular = MSupportedPlan::query()->get()
            ->map(fn (MSupportedPlan $option) => $row($option, (int) $option->first_program, false));

        $finale = Schema::hasColumn('m_supported_plan', 'finale')
            ? MSupportedPlan::query()
                ->withoutGlobalScope(MSupportedPlan::FINALE_SCOPE)
                ->where('finale', true)
                ->where('first_program', Finale::FIRST_PROGRAM->value)
                ->get()
                ->flatMap(fn (MSupportedPlan $option) => [
                    $row($option, FirstProgram::CHALLENGE->value, true),
                    $row($option, FirstProgram::FUTURE_8->value, true),
                ])
            : collect();

        return response()->json($regular->concat($finale)->values());
    }

    public function afternoonPrograms(): JsonResponse
    {
        return response()->json([
            'first_programs' => ProgramCatalog::afternoonFirstProgramIds(),
        ]);
    }

}
