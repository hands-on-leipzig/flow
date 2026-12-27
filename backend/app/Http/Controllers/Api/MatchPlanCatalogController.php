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
use App\Services\VolunteerSearchFinder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MatchPlanCatalogController extends Controller
{
    /** Search time for one proposal. */
    private const PROPOSAL_SECONDS = 10.0;

    /** Programs whose plans are stored in m_match. */
    private const PROGRAM_RULE = 'required|integer|in:3,8';

    private const GAME_ROUNDS_RULE = 'nullable|integer|min:1';

    /** The one finale plan both programs share; stored under MatchPlanRules::FINALE_FIRST_PROGRAM. */
    private const FINALE_RULE = 'nullable|boolean';

    public function __construct(
        private readonly MatchPlanPairingQuality $pairingQuality,
        private readonly MatchPlanRules $rules,
        private readonly MatchPlanOptimizer $optimizer,
        private readonly VolunteerSearchFinder $volunteerSearches,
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
            'finale' => self::FINALE_RULE,
        ]);
        $finale = $request->boolean('finale');
        $firstProgram = $this->firstProgram($data, $finale);
        $rules = $this->rulesFor($finale);

        $program = FirstProgramId::from($firstProgram);
        $maxRounds = $this->maxRounds($firstProgram, $finale);

        $key = static fn ($row, ?int $gameRounds) => "{$row->teams}-{$row->lanes}-{$row->tables}-{$gameRounds}";
        $matchesByKey = $this->catalog(MMatch::query(), $finale)
            ->where('first_program', $firstProgram)
            ->orderBy('round')
            ->orderBy('match_no')
            ->get()
            ->groupBy(static fn ($row) => $key($row, $row->game_rounds));

        $plans = $this->catalog(MSupportedPlan::query(), $finale)
            ->where('first_program', $firstProgram)
            ->orderBy('teams')
            ->orderBy('lanes')
            ->orderBy('tables')
            ->orderBy('game_rounds')
            ->get()
            ->map(function ($row) use ($key, $matchesByKey, $program, $maxRounds, $rules) {
                [$teams, $lanes, $tables] = [(int) $row->teams, (int) $row->lanes, (int) $row->tables];
                $gameRounds = $this->gameRounds($program, $teams, $lanes, $row->game_rounds, $rules);
                $matches = ($matchesByKey->get($key($row, $gameRounds)) ?? $matchesByKey->get($key($row, null)))?->toArray();

                return [
                    'teams' => $teams,
                    'lanes' => $lanes,
                    'tables' => $tables,
                    'game_rounds' => $gameRounds,
                    'problem' => $rules->problem($program, $teams, $lanes, $maxRounds, $gameRounds),
                    'violations' => $matches === null
                        ? []
                        : $rules->violations($program, $matches, $teams, $lanes, $tables, $gameRounds),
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
            'game_rounds' => self::GAME_ROUNDS_RULE,
            'finale' => self::FINALE_RULE,
        ]);
        $finale = $request->boolean('finale');
        $rules = $this->rulesFor($finale);
        $optimizer = $finale ? $this->optimizer->forFinale() : $this->optimizer;
        $chosenGameRounds = $data['game_rounds'] ?? null;
        unset($data['game_rounds'], $data['finale']);
        $combination = array_map('intval', $data);
        $combination['first_program'] = $this->firstProgram($combination, $finale);
        ['teams' => $teams, 'lanes' => $lanes, 'tables' => $tables] = $combination;
        $program = FirstProgramId::from($combination['first_program']);

        $gameRounds = $this->gameRounds($program, $teams, $lanes, $chosenGameRounds, $rules);

        $supported = $this->catalog(MSupportedPlan::query(), $finale)
            ->where($combination)
            ->where(fn ($query) => $query->where('game_rounds', $gameRounds)->orWhereNull('game_rounds'))
            ->exists();
        if (! $supported) {
            return response()->json(['error' => 'Diese Kombination steht nicht in m_supported_plan.'], 422);
        }
        $problem = $rules->problem($program, $teams, $lanes, $this->maxRounds($combination['first_program'], $finale), $gameRounds);
        if ($problem !== null) {
            return response()->json(['error' => $problem], 422);
        }

        set_time_limit((int) self::PROPOSAL_SECONDS + 30);
        $stored = MMatch::storedPlan($program->value, $teams, $lanes, $tables, $gameRounds, $finale)->toArray();
        $search = $finale ? null : $this->volunteerSearches->find($program, $teams, $lanes, $tables, $gameRounds);
        $matches = $optimizer->optimize($program, $teams, $lanes, $tables, self::PROPOSAL_SECONDS, gameRounds: $gameRounds, volunteers: $search, stored: $stored);
        $better = $stored === []
            || $optimizer->isBetter($program, $matches, $stored, $teams, $lanes, $tables, $gameRounds, $search);

        return response()->json([
            'matches' => $matches,
            'quality' => $this->qualitySummary($matches, $teams, $tables),
            'violations' => $rules->violations($program, $matches, $teams, $lanes, $tables, $gameRounds),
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
            'game_rounds' => self::GAME_ROUNDS_RULE,
            'finale' => self::FINALE_RULE,
        ]);

        $finale = $request->boolean('finale');
        $rules = $this->rulesFor($finale);
        $data['first_program'] = $this->firstProgram($data, $finale);
        $maxRounds = $finale ? MatchPlanRules::FINALE_GAME_ROUNDS : $this->maxMatchRounds((int) $data['first_program']);
        if ($maxRounds === null) {
            return response()->json(['error' => 'Program does not support match plans'], 422);
        }

        $gameRounds = $this->gameRounds(FirstProgramId::from((int) $data['first_program']), (int) $data['teams'], (int) $data['lanes'], $data['game_rounds'] ?? null, $rules);
        $matches = MMatch::storedPlan((int) $data['first_program'], (int) $data['teams'], (int) $data['lanes'], (int) $data['tables'], $gameRounds, $finale);

        $comment = $matches->isNotEmpty()
            ? (string) ($matches->first()->comment ?? '')
            : '';

        return response()->json([
            'exists' => $matches->isNotEmpty(),
            'first_program' => (int) $data['first_program'],
            'teams' => (int) $data['teams'],
            'lanes' => (int) $data['lanes'],
            'tables' => (int) $data['tables'],
            'game_rounds' => $gameRounds,
            'comment' => $comment,
            'max_match_rounds' => $maxRounds,
            'finale' => $finale,
            'jury_windows' => $rules->juryWindows(FirstProgramId::from((int) $data['first_program']), (int) $data['teams'], (int) $data['lanes'], $gameRounds),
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
            'game_rounds' => self::GAME_ROUNDS_RULE,
            'finale' => self::FINALE_RULE,
            'comment' => 'nullable|string|max:5000',
            'matches' => 'required|array|min:1',
            'matches.*.round' => 'required|integer|min:0',
            'matches.*.match_no' => 'required|integer|min:1',
            'matches.*.table_1' => 'required|integer|in:1,2,3,4',
            'matches.*.table_2' => 'required|integer|in:1,2,3,4',
            'matches.*.table_1_team' => 'required|integer|min:0',
            'matches.*.table_2_team' => 'required|integer|min:0',
        ]);

        $finale = $request->boolean('finale');
        $firstProgram = $this->firstProgram($data, $finale);
        $teams = (int) $data['teams'];
        $lanes = (int) $data['lanes'];
        $tables = (int) $data['tables'];
        $gameRounds = $this->gameRounds(FirstProgramId::from($firstProgram), $teams, $lanes, $data['game_rounds'] ?? null, $this->rulesFor($finale));
        $comment = isset($data['comment']) ? trim((string) $data['comment']) : '';
        $comment = $comment === '' ? null : $comment;
        $maxRounds = $finale ? MatchPlanRules::FINALE_GAME_ROUNDS : $this->maxMatchRounds($firstProgram);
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
                'game_rounds' => $gameRounds,
                'comment' => $comment,
                'round' => (int) $match['round'],
                'match_no' => (int) $match['match_no'],
                'table_1' => (int) $match['table_1'],
                'table_2' => (int) $match['table_2'],
                'table_1_team' => (int) $match['table_1_team'],
                'table_2_team' => (int) $match['table_2_team'],
            ] + ($finale ? ['finale' => true] : []);
        }

        DB::transaction(function () use ($firstProgram, $teams, $lanes, $tables, $gameRounds, $rows, $finale) {
            MMatch::query()->forCombination($firstProgram, $teams, $lanes, $tables, $gameRounds, $finale)->delete();
            MMatch::query()->insert($rows);
        });

        $saved = MMatch::storedPlan($firstProgram, $teams, $lanes, $tables, $gameRounds, $finale);

        return response()->json([
            'exists' => true,
            'first_program' => $firstProgram,
            'teams' => $teams,
            'lanes' => $lanes,
            'tables' => $tables,
            'game_rounds' => $gameRounds,
            'comment' => $comment ?? '',
            'max_match_rounds' => $maxRounds,
            'finale' => $finale,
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
            'game_rounds' => self::GAME_ROUNDS_RULE,
            'finale' => self::FINALE_RULE,
        ]);

        $finale = $request->boolean('finale');
        $firstProgram = $this->firstProgram($data, $finale);
        $gameRounds = $this->gameRounds(FirstProgramId::from($firstProgram), (int) $data['teams'], (int) $data['lanes'], $data['game_rounds'] ?? null, $this->rulesFor($finale));
        $deleted = MMatch::query()
            ->forCombination($firstProgram, (int) $data['teams'], (int) $data['lanes'], (int) $data['tables'], $gameRounds, $finale)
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
            'game_rounds' => self::GAME_ROUNDS_RULE,
            'finale' => self::FINALE_RULE,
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
        $finale = $request->boolean('finale');
        $result['violations'] = $this->rulesFor($finale)->violations(
            FirstProgramId::from($this->firstProgram($data, $finale)),
            $data['matches'],
            (int) $data['teams'],
            (int) $data['lanes'],
            (int) $data['tables'],
            isset($data['game_rounds']) ? (int) $data['game_rounds'] : null,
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

    /** Game rounds without the test round; what the rules expect unless a number is given. */
    private function gameRounds(FirstProgramId $program, int $teams, int $lanes, int|string|null $chosen, MatchPlanRules $rules): int
    {
        return $chosen === null ? $rules->rounds($program, $teams, $lanes) - 1 : (int) $chosen;
    }

    private function rulesFor(bool $finale): MatchPlanRules
    {
        return $finale ? $this->rules->forFinale() : $this->rules;
    }

    /** @param  array<string, mixed>  $data */
    private function firstProgram(array $data, bool $finale): int
    {
        return $finale ? MatchPlanRules::FINALE_FIRST_PROGRAM->value : (int) $data['first_program'];
    }

    private function maxRounds(int $firstProgram, bool $finale): int
    {
        return $finale ? MatchPlanRules::FINALE_GAME_ROUNDS : (int) $this->maxMatchRounds($firstProgram);
    }

    /** Regular rows, or with $finale only the finale rows regular events never see. */
    private function catalog(Builder $query, bool $finale): Builder
    {
        return $finale
            ? $query->withoutGlobalScope(MMatch::FINALE_SCOPE)->where($query->getModel()->qualifyColumn('finale'), true)
            : $query;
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
