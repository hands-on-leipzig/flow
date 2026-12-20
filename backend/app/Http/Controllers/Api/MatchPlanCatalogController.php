<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram as FirstProgramId;
use App\Http\Controllers\Controller;
use App\Models\FirstProgram;
use App\Models\MMatch;
use App\Models\MSupportedPlan;
use App\Services\MatchPlanOptimizer;
use App\Services\MatchPlanPairingQuality;
use App\Services\MatchPlanRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MatchPlanCatalogController extends Controller
{
    /** Search time for one proposal. */
    private const PROPOSAL_SECONDS = 10.0;

    /** Programs whose plans are stored in m_match. */
    private const PROGRAM_RULE = 'required|integer|in:3,8';

    public function __construct(
        private readonly MatchPlanPairingQuality $pairingQuality,
        private readonly MatchPlanRules $rules,
        private readonly MatchPlanOptimizer $optimizer,
    ) {}

    public function programs(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $programs = FirstProgram::query()
            ->whereNotNull('max_match_rounds')
            ->orderBy('sequence')
            ->get([
                'id',
                'name',
                'display_name',
                'letter',
                'sequence',
                'max_match_rounds',
                'color_hex',
            ]);

        return response()->json(['programs' => $programs]);
    }

    /**
     * Combinations from m_supported_plan with the quality of their stored plan.
     * Without an own plan in m_match the quality stays null.
     * "problem" says why no plan can be calculated for a combination.
     */
    public function supported(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => self::PROGRAM_RULE,
        ]);
        $firstProgram = (int) $data['first_program'];

        $program = FirstProgramId::from($firstProgram);
        $maxRounds = (int) $this->maxMatchRounds($firstProgram);

        $key = static fn ($row) => "{$row->teams}-{$row->lanes}-{$row->tables}";
        $matchesByKey = MMatch::query()
            ->where('first_program', $firstProgram)
            ->orderBy('round')
            ->orderBy('match_no')
            ->get()
            ->groupBy($key);

        $plans = MSupportedPlan::query()
            ->where('first_program', $firstProgram)
            ->orderBy('teams')
            ->orderBy('lanes')
            ->orderBy('tables')
            ->get()
            ->map(function ($row) use ($key, $matchesByKey, $program, $maxRounds) {
                $matches = $matchesByKey->get($key($row))?->toArray();
                [$teams, $lanes, $tables] = [(int) $row->teams, (int) $row->lanes, (int) $row->tables];

                return [
                    'teams' => $teams,
                    'lanes' => $lanes,
                    'tables' => $tables,
                    'problem' => $this->rules->problem($program, $teams, $lanes, $maxRounds),
                    'violations' => $matches === null
                        ? []
                        : $this->rules->violations($program, $matches, $teams, $lanes, $tables),
                    'quality' => $matches === null ? null : $this->qualitySummary($matches, $teams, $tables),
                ];
            });

        return response()->json(['plans' => $plans]);
    }

    /**
     * Calculate a plan for one combination of m_supported_plan of a program with stored plans. Stores nothing.
     */
    public function propose(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => self::PROGRAM_RULE,
            'teams' => 'required|integer|min:2',
            'lanes' => 'required|integer|min:1',
            'tables' => 'required|integer|in:2,4',
        ]);
        $combination = array_map('intval', $data);
        ['teams' => $teams, 'lanes' => $lanes, 'tables' => $tables] = $combination;
        $program = FirstProgramId::from($combination['first_program']);

        if (! MSupportedPlan::query()->where($combination)->exists()) {
            return response()->json(['error' => 'Diese Kombination steht nicht in m_supported_plan.'], 422);
        }
        $problem = $this->rules->problem($program, $teams, $lanes, (int) $this->maxMatchRounds($combination['first_program']));
        if ($problem !== null) {
            return response()->json(['error' => $problem], 422);
        }

        set_time_limit((int) self::PROPOSAL_SECONDS + 30);
        $matches = $this->optimizer->optimize($program, $teams, $lanes, $tables, self::PROPOSAL_SECONDS);

        $stored = MMatch::query()->where($combination)->orderBy('round')->orderBy('match_no')->get()->toArray();
        $better = $stored === []
            || $this->optimizer->rank($program, $matches, $teams, $lanes, $tables) < $this->optimizer->rank($program, $stored, $teams, $lanes, $tables);

        return response()->json([
            'matches' => $matches,
            'quality' => $this->qualitySummary($matches, $teams, $tables),
            'violations' => $this->rules->violations($program, $matches, $teams, $lanes, $tables),
            'better' => $better,
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => 'required|integer|exists:m_first_program,id',
            'teams' => 'required|integer|min:2',
            'lanes' => 'required|integer|min:1',
            'tables' => 'required|integer|in:2,4',
        ]);

        $maxRounds = $this->maxMatchRounds((int) $data['first_program']);
        if ($maxRounds === null) {
            return response()->json(['error' => 'Program does not support match plans'], 422);
        }

        $matches = MMatch::query()
            ->where('first_program', $data['first_program'])
            ->where('teams', $data['teams'])
            ->where('lanes', $data['lanes'])
            ->where('tables', $data['tables'])
            ->orderBy('round')
            ->orderBy('match_no')
            ->get();

        $comment = $matches->isNotEmpty()
            ? (string) ($matches->first()->comment ?? '')
            : '';

        return response()->json([
            'exists' => $matches->isNotEmpty(),
            'first_program' => (int) $data['first_program'],
            'teams' => (int) $data['teams'],
            'lanes' => (int) $data['lanes'],
            'tables' => (int) $data['tables'],
            'comment' => $comment,
            'max_match_rounds' => $maxRounds,
            'jury_windows' => $this->rules->juryWindows(FirstProgramId::from((int) $data['first_program']), (int) $data['teams'], (int) $data['lanes']),
            'matches' => $matches,
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => 'required|integer|exists:m_first_program,id',
            'teams' => 'required|integer|min:2',
            'lanes' => 'required|integer|min:1',
            'tables' => 'required|integer|in:2,4',
            'comment' => 'nullable|string|max:5000',
            'matches' => 'required|array|min:1',
            'matches.*.round' => 'required|integer|min:0',
            'matches.*.match_no' => 'required|integer|min:1',
            'matches.*.table_1' => 'required|integer|in:1,2,3,4',
            'matches.*.table_2' => 'required|integer|in:1,2,3,4',
            'matches.*.table_1_team' => 'required|integer|min:0',
            'matches.*.table_2_team' => 'required|integer|min:0',
        ]);

        $firstProgram = (int) $data['first_program'];
        $teams = (int) $data['teams'];
        $lanes = (int) $data['lanes'];
        $tables = (int) $data['tables'];
        $comment = isset($data['comment']) ? trim((string) $data['comment']) : '';
        $comment = $comment === '' ? null : $comment;
        $maxRounds = $this->maxMatchRounds($firstProgram);
        if ($maxRounds === null) {
            return response()->json(['error' => 'Program does not support match plans'], 422);
        }

        $error = $this->validateMatchStructure($data['matches'], $teams, $tables, $maxRounds);
        if ($error !== null) {
            return response()->json(['error' => $error], 422);
        }

        $rows = [];
        foreach ($data['matches'] as $match) {
            $rows[] = [
                'first_program' => $firstProgram,
                'teams' => $teams,
                'lanes' => $lanes,
                'tables' => $tables,
                'comment' => $comment,
                'round' => (int) $match['round'],
                'match_no' => (int) $match['match_no'],
                'table_1' => (int) $match['table_1'],
                'table_2' => (int) $match['table_2'],
                'table_1_team' => (int) $match['table_1_team'],
                'table_2_team' => (int) $match['table_2_team'],
            ];
        }

        DB::transaction(function () use ($firstProgram, $teams, $lanes, $tables, $rows) {
            MMatch::query()
                ->where('first_program', $firstProgram)
                ->where('teams', $teams)
                ->where('lanes', $lanes)
                ->where('tables', $tables)
                ->delete();
            MMatch::query()->insert($rows);
        });

        $saved = MMatch::query()
            ->where('first_program', $firstProgram)
            ->where('teams', $teams)
            ->where('lanes', $lanes)
            ->where('tables', $tables)
            ->orderBy('round')
            ->orderBy('match_no')
            ->get();

        return response()->json([
            'exists' => true,
            'first_program' => $firstProgram,
            'teams' => $teams,
            'lanes' => $lanes,
            'tables' => $tables,
            'comment' => $comment ?? '',
            'max_match_rounds' => $maxRounds,
            'matches' => $saved,
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => 'required|integer|exists:m_first_program,id',
            'teams' => 'required|integer|min:2',
            'lanes' => 'required|integer|min:1',
            'tables' => 'required|integer|in:2,4',
        ]);

        $deleted = MMatch::query()
            ->where('first_program', $data['first_program'])
            ->where('teams', $data['teams'])
            ->where('lanes', $data['lanes'])
            ->where('tables', $data['tables'])
            ->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
        ]);
    }

    public function quality(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }

        $data = $request->validate([
            'first_program' => self::PROGRAM_RULE,
            'teams' => 'required|integer|min:2',
            'lanes' => 'required|integer|min:1',
            'tables' => 'required|integer|in:2,4',
            'matches' => 'required|array',
            'matches.*.round' => 'required|integer|min:0',
            'matches.*.match_no' => 'required|integer|min:1',
            'matches.*.table_1' => 'required|integer',
            'matches.*.table_2' => 'required|integer',
            'matches.*.table_1_team' => 'required|integer|min:0',
            'matches.*.table_2_team' => 'required|integer|min:0',
        ]);

        $result = $this->pairingQuality->evaluate(
            $data['matches'],
            (int) $data['teams'],
            (int) $data['tables'],
        );

        $result['pauses'] = $this->pairingQuality->pauses($data['matches'], (int) $data['teams']);
        $result['violations'] = $this->rules->violations(
            FirstProgramId::from((int) $data['first_program']),
            $data['matches'],
            (int) $data['teams'],
            (int) $data['lanes'],
            (int) $data['tables'],
        );

        return response()->json($result);
    }

    /**
     * @param  list<array<string, mixed>>  $matches
     * @return array<string, int|float>
     */
    private function qualitySummary(array $matches, int $teams, int $tables): array
    {
        $pairing = $this->pairingQuality->evaluate($matches, $teams, $tables);
        $summary = collect($pairing['match_summary']);

        return [
            'q4_ok_count' => $pairing['q4_ok_count'],
            'q2_ok_count' => $pairing['q2_ok_count'],
            'q2_1_count' => $summary->where('tables', 1)->count(),
            'q3_ok_count' => $pairing['q3_ok_count'],
            'q3_2_count' => $summary->where('q3_ok', false)->where('teams', '>=', 2)->count(),
            'q5_idle_stddev' => round($this->pairingQuality->pauses($matches, $teams)['stddev'], 2),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $matches
     */
    private function validateMatchStructure(array $matches, int $teams, int $tables, int $maxRounds): ?string
    {
        $expectedPerRound = (int) ceil($teams / 2);
        $byRound = [];

        foreach ($matches as $match) {
            $round = (int) $match['round'];
            $matchNo = (int) $match['match_no'];
            $t1 = (int) $match['table_1'];
            $t2 = (int) $match['table_2'];
            $team1 = (int) $match['table_1_team'];
            $team2 = (int) $match['table_2_team'];

            if ($round > $maxRounds) {
                return "Round {$round} exceeds max_match_rounds ({$maxRounds})";
            }
            if ($team1 > $teams || $team2 > $teams) {
                return 'Team number exceeds teams count';
            }

            $pairOk = ($t1 === 1 && $t2 === 2) || ($t1 === 3 && $t2 === 4);
            if (! $pairOk) {
                return 'Each match must use table pair 1+2 or 3+4';
            }
            if ($tables === 2 && ! ($t1 === 1 && $t2 === 2)) {
                return 'With 2 tables only pair 1+2 is allowed';
            }

            $byRound[$round][$matchNo] = true;
        }

        if (! isset($byRound[0]) || ! isset($byRound[1])) {
            return 'Rounds 0 (TR) and 1 are required';
        }

        foreach ($byRound as $round => $nos) {
            if (count($nos) !== $expectedPerRound) {
                return "Round {$round} must have exactly {$expectedPerRound} matches";
            }
            for ($i = 1; $i <= $expectedPerRound; $i++) {
                if (! isset($nos[$i])) {
                    return "Round {$round} is missing match_no {$i}";
                }
            }
        }

        return null;
    }

    private function maxMatchRounds(int $firstProgramId): ?int
    {
        $value = FirstProgram::query()->where('id', $firstProgramId)->value('max_match_rounds');

        return $value === null ? null : (int) $value;
    }

    private function denyUnlessAdmin(Request $req): ?JsonResponse
    {
        $user = $req->user();
        if (! $user || ! $user->isFlowAdmin()) {
            return response()->json(['error' => 'Forbidden - admin role required'], 403);
        }

        return null;
    }
}
