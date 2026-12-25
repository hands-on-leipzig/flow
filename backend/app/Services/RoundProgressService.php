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
 * How many matches of a round are scored: "5 von 8".
 * Only sheets confirmed by referee and team count, as in the public results.
 * No-show teams and empty places are not waited for.
 * The numbers are an extra: without them the releases still work.
 */
class RoundProgressService
{
    private const PRELIMINARY_ROUNDS = ['vr1' => 1, 'vr2' => 2, 'vr3' => 3];

    private const FINAL_ROUNDS = ['VF' => 'vf', 'HF' => 'hf'];

    /**
     * Preliminary matches come from the plan, scores and finals from HOT.
     * HOT does not store the round of a sheet: the n-th sheet of a team belongs to round n.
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
            $matches = $this->matches($event->id, FirstProgram::CHALLENGE);
            foreach (self::PRELIMINARY_ROUNDS as $key => $round) {
                $progress[$key] = $this->count(
                    $matches->get($round, collect()),
                    fn (object $team) => (int) ($sheets[$team->team_number_hot] ?? 0) >= $round,
                );
            }

            return array_filter($progress + $this->finals($region));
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

            return $this->matches($event->id, FirstProgram::FUTURE_8)
                ->map(fn (Collection $matches, int $round) => $this->count(
                    $matches,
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
     * Teams of every match, by round. The test round is left out.
     *
     * @return Collection<int, Collection<int, list<object>>>
     */
    private function matches(int $eventId, FirstProgram $program): Collection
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
            ->map(fn (Collection $round) => $round->map(fn (object $match) => array_values(array_filter([
                $teams->get((int) $match->table_1_team),
                $teams->get((int) $match->table_2_team),
            ]))));
    }

    /**
     * @param  Collection<int, list<object>>  $matches
     * @param  callable(object): bool  $isScored
     * @return array{done: int, total: int}|null
     */
    private function count(Collection $matches, callable $isScored): ?array
    {
        $played = $matches->filter(fn (array $teams) => $teams !== []);
        if ($played->isEmpty()) {
            return null;
        }

        return [
            'done' => $played->filter(fn (array $teams) => collect($teams)->every($isScored))->count(),
            'total' => $played->count(),
        ];
    }

    /**
     * @return array<string, array{done: int, total: int}>
     */
    private function finals(int $region): array
    {
        $done = $this->hotSheets($region)
            ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
            ->groupBy('r.type', 'm.id')
            ->havingRaw('count(*) >= 2')
            ->get(['r.type', 'm.id'])
            ->countBy('type');

        return DB::connection('contao')->table('hot_round as r')
            ->join('hot_tournament as t', 'r.tournament', '=', 't.id')
            ->where('t.region', $region)
            ->whereIn('r.type', array_keys(self::FINAL_ROUNDS))
            ->where('r.matches', '>', 0)
            ->pluck('r.matches', 'r.type')
            ->mapWithKeys(fn ($total, string $type) => [self::FINAL_ROUNDS[$type] => [
                'done' => min((int) $total, (int) ($done[$type] ?? 0)),
                'total' => (int) $total,
            ]])
            ->all();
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
