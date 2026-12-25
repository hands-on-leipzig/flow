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

    private const FINAL_ROUNDS = ['VF' => 'vf', 'HF' => 'hf'];

    /**
     * The teams of the preliminary rounds come from the plan, scores and finals from SCORE (Contao, tables hot_*).
     * SCORE does not store the round of a sheet: the n-th sheet of a team belongs to round n.
     *
     * @return array<string, array{done: int, total: int}>
     */
    public function challenge(Event $event): array
    {
        try {
            $region = (int) (ProgramCatalog::contaoId($event) ?: $event->id);
            $sheets = $this->hotSheets($region)
                ->where('r.type', 'VR')
                ->join('hot_teams as te', 'a.team', '=', 'te.id')
                ->pluck('te.team_id')
                ->countBy();

            $progress = [];
            $teams = $this->teamsByRound($event->id, FirstProgram::CHALLENGE);
            foreach (self::PRELIMINARY_ROUNDS as $key => $round) {
                $progress[$key] = $this->count(
                    $teams->get($round, collect()),
                    fn (object $team) => (int) ($sheets[$team->team_number_hot] ?? 0) >= $round,
                );
            }

            return array_filter($progress) + $this->finals($region);
        } catch (Throwable $e) {
            Log::warning("Round progress for event {$event->id}: ".$e->getMessage());

            return [];
        }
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

    /**
     * Two teams per match. A round SCORE has not set up yet has a total of 0.
     *
     * @return array<string, array{done: int, total: int}>
     */
    private function finals(int $region): array
    {
        $done = $this->hotSheets($region)
            ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
            ->pluck('r.type')
            ->countBy();

        $matches = DB::connection('contao')->table('hot_round as r')
            ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
            ->where('t.region', $region)
            ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
            ->where('r.matches', '>', 0)
            ->pluck('r.matches', 'r.type');

        $progress = [];
        foreach (self::FINAL_ROUNDS as $type => $key) {
            $total = (int) ($matches[$type] ?? 0) * 2;
            $progress[$key] = ['done' => min($total, (int) ($done[$type] ?? 0)), 'total' => $total];
        }

        return $progress;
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
