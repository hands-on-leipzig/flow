<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Models\Event;
use App\Support\ProgramCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How many teams have their score of a round: "3 von 5".
 * Only sheets confirmed by referee and team count, as in the public results.
 * No-show teams and empty places are not waited for.
 * The numbers are an extra: without them the releases still work.
 */
class RoundProgressService
{
    private const PRELIMINARY_ROUNDS = ['vr1' => 1, 'vr2' => 2, 'vr3' => 3];

    /** Key by round type in SCORE, with the group code in the plan. */
    private const FINAL_ROUNDS = ['VF' => ['vf', 'r_final_8'], 'HF' => ['hf', 'r_final_4']];

    /**
     * Teams per round come from the plan, scores from SCORE (Contao, tables hot_*).
     * SCORE does not store the round of a sheet: the n-th sheet of a team belongs to round n.
     * Rounds that are not played are left out. Without a connection to SCORE "done" is null.
     *
     * @return array<string, array{done: int|null, total: int}>
     */
    public function challenge(Event $event): array
    {
        $scores = $this->challengeScores($event);

        $progress = [];
        $teams = $this->teamsByRound($event->id, FirstProgram::CHALLENGE);
        foreach (self::PRELIMINARY_ROUNDS as $key => $round) {
            $playing = $teams->get($round, collect());
            if ($playing->isEmpty()) {
                continue;
            }
            $progress[$key] = [
                'done' => $scores === null ? null : $playing
                    ->filter(fn (object $team) => (int) ($scores['sheets'][$team->team_number_hot] ?? 0) >= $round)
                    ->count(),
                'total' => $playing->count(),
            ];
        }

        $planned = $this->plannedFinals($event->id);
        foreach (self::FINAL_ROUNDS as $type => [$key, $code]) {
            // Two teams per match.
            $total = 2 * (int) ($scores['matches'][$type] ?? $planned[$code] ?? 0);
            if ($total > 0) {
                $progress[$key] = [
                    'done' => $scores === null ? null : min($total, (int) ($scores['finals'][$type] ?? 0)),
                    'total' => $total,
                ];
            }
        }

        return $progress;
    }

    /**
     * @return array{sheets: Collection<int|string, int>, finals: Collection<string, int>, matches: Collection<string, int>}|null
     */
    private function challengeScores(Event $event): ?array
    {
        try {
            $region = (int) (ProgramCatalog::contaoId($event) ?: $event->id);

            return [
                'sheets' => $this->hotSheets($region)
                    ->where('r.type', 'VR')
                    ->join('hot_teams as te', 'a.team', '=', 'te.id')
                    ->pluck('te.team_id')
                    ->countBy(),
                'finals' => $this->hotSheets($region)
                    ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
                    ->pluck('r.type')
                    ->countBy(),
                'matches' => DB::connection('contao')->table('hot_round as r')
                    ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
                    ->where('t.region', $region)
                    ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
                    ->where('r.matches', '>', 0)
                    ->pluck('r.matches', 'r.type'),
            ];
        } catch (Throwable $e) {
            Log::warning("Round progress for event {$event->id}: ".$e->getMessage());

            return null;
        }
    }

    /** @return Collection<string, int> matches by group code */
    private function plannedFinals(int $eventId): Collection
    {
        return DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as round', 'round.id', '=', 'ag.activity_type_detail')
            ->join('m_activity_type_detail as kind', 'kind.id', '=', 'a.activity_type_detail')
            ->where('ag.plan', DB::table('plan')->where('event', $eventId)->max('id'))
            ->where('kind.code', 'r_match')
            ->whereIn('round.code', array_column(self::FINAL_ROUNDS, 1))
            ->pluck('round.code')
            ->countBy();
    }

    /**
     * @return array<int, array{done: int, total: int}> by round
     */
    public function future(Event $event): array
    {
        try {
            $scored = DB::table('scor_sheet')
                ->where('event', $event->id)
                ->where('kind', 'referee')
                ->where('confirmed_referee', 1)
                ->where('confirmed_team', 1)
                ->get(['team', 'round'])
                ->mapWithKeys(fn (object $sheet) => [$sheet->round.'-'.$sheet->team => true]);

            return $this->teamsByRound($event->id, FirstProgram::FUTURE_8)
                ->map(fn (Collection $teams, int $round) => $this->count(
                    $teams,
                    fn (object $team) => $scored->has($round.'-'.$team->id),
                ))
                ->filter()
                ->all();
        } catch (Throwable $e) {
            Log::warning("Round progress for event {$event->id}: ".$e->getMessage());

            return [];
        }
    }

    /**
     * Teams that play in a round. The test round is left out.
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function teamsByRound(int $eventId, FirstProgram $program): Collection
    {
        $planId = DB::table('plan')->where('event', $eventId)->max('id');
        if (! $planId) {
            return collect();
        }

        $teams = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->where('team_plan.plan', $planId)
            ->where('team.first_program', $program->value)
            ->where(fn ($query) => $query->whereNull('team_plan.noshow')->orWhere('team_plan.noshow', 0))
            ->get(['team_plan.team_number_plan', 'team.id', 'team.team_number_hot'])
            ->keyBy('team_number_plan');

        return DB::table('match')
            ->where('plan', $planId)
            ->where('first_program', $program->value)
            ->where('round', '>', 0)
            ->get(['round', 'table_1_team', 'table_2_team'])
            ->groupBy(fn (object $match) => (int) $match->round)
            ->map(fn (Collection $matches) => $teams->only(
                $matches->flatMap(fn (object $match) => [(int) $match->table_1_team, (int) $match->table_2_team])->all(),
            ));
    }

    /**
     * @param  Collection<int, object>  $teams
     * @param  callable(object): bool  $isScored
     * @return array{done: int, total: int}|null
     */
    private function count(Collection $teams, callable $isScored): ?array
    {
        return $teams->isEmpty() ? null : [
            'done' => $teams->filter($isScored)->count(),
            'total' => $teams->count(),
        ];
    }

    private function hotSheets(int $region): Builder
    {
        return DB::connection('contao')->table('hot_round as r')
            ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
            ->join('hot_match as m', 'm.round', '=', 'r.id')
            ->join('hot_assessment as a', 'a.matchx', '=', 'm.id')
            ->where('t.region', $region)
            ->where('a.confirmed_team', '1')
            ->where('a.confirmed_referee', '1');
    }
}
