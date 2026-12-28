<?php

namespace App\Services;

use App\Models\Event;
use App\Models\FirstProgram;
use App\Support\ProgramCatalog;
use Illuminate\Support\Facades\DB;

/**
 * "Freiwilliges Team" in the Cockpit: who fills the empty place of each round (odd team count),
 * and the one switch that lets outputs name these teams.
 */
class CockpitVolunteerService
{
    /** Team number in the plan; null leaves the place empty. */
    public const CHOICE_RULES = ['team' => ['present', 'nullable', 'integer', 'min:1']];

    public function __construct(private VolunteerTeams $volunteers) {}

    /**
     * Programs without an empty place are left out, so an even team count gives an empty list.
     *
     * @return array{public: bool, programs: list<array<string, mixed>>}
     */
    public function state(Event $event): array
    {
        $planId = $this->planId($event);
        if ($planId === null) {
            return ['public' => false, 'programs' => []];
        }

        $programs = [];
        foreach ($this->volunteers->overview($planId) as $programId => $overview) {
            $program = FirstProgram::find($programId);
            $programs[] = [
                'program_label' => ProgramCatalog::officialNameHtml($programId, (string) ($program->name ?? '')),
                'logo_stem' => $program->logo_stem ?? null,
                'sequence' => (int) ($program->sequence ?? 999),
                'teams' => $this->teams($event, $planId, $programId, $overview['teams']),
                'places' => $this->places($overview['places']),
            ];
        }
        usort($programs, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        return ['public' => $this->volunteers->isPublic($planId), 'programs' => $programs];
    }

    /** @return array{public: bool, programs: list<array<string, mixed>>} */
    public function choose(Event $event, int $matchId, ?int $team): array
    {
        $planId = $this->planId($event);
        if ($planId === null || ! DB::table('match')->where('id', $matchId)->where('plan', $planId)->exists()) {
            abort(404, 'Match nicht gefunden.');
        }

        try {
            DB::transaction(fn () => $this->volunteers->set($matchId, $team));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return $this->state($event);
    }

    /** @return array{public: bool, programs: list<array<string, mixed>>} */
    public function publish(Event $event, bool $enabled): array
    {
        $this->setPublic($event, $enabled);

        return $this->state($event);
    }

    /** For "Alles zurücksetzen": the teams stay, outputs stop naming them. */
    public function withdraw(Event $event): void
    {
        $this->setPublic($event, false);
    }

    /** Changes the latest row: a new one would count as another publication. */
    private function setPublic(Event $event, bool $enabled): void
    {
        $latest = DB::table('publication')
            ->where('event', $event->id)
            ->orderByDesc('last_change')
            ->orderByDesc('id')
            ->first(['id', 'last_change']);

        if ($latest !== null) {
            DB::table('publication')->where('id', $latest->id)->update([
                'volunteer_public' => $enabled,
                'last_change' => $latest->last_change,
            ]);
        } elseif ($enabled) {
            // No row means level 1, see PublishController::getPublicationLevel.
            DB::table('publication')->insert([
                'event' => $event->id, 'level' => 1, 'last_change' => now(), 'volunteer_public' => true,
            ]);
        }
    }

    /**
     * @param  list<int>  $numbers  team numbers in the plan
     * @return list<array{number: int, name: string, noshow: bool}>
     */
    private function teams(Event $event, int $planId, int $programId, array $numbers): array
    {
        $teams = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->where('team_plan.plan', $planId)
            ->where('team.event', $event->id)
            ->where('team.first_program', $programId)
            ->get(['team_plan.team_number_plan', 'team_plan.noshow', 'team.name'])
            ->keyBy(fn (object $team) => (int) $team->team_number_plan);

        return array_map(fn (int $number) => [
            'number' => $number,
            // The same stand-in as in the outputs while fewer teams are registered than planned.
            'name' => trim((string) ($teams->get($number)->name ?? '')) ?: sprintf('T%02d', $number),
            'noshow' => (bool) ($teams->get($number)->noshow ?? false),
        ], $numbers);
    }

    /**
     * @param  list<array{match: int, round: int, opponent: int, possible: list<int>, proposal: int|null}>  $places
     * @return list<array<string, mixed>>
     */
    private function places(array $places): array
    {
        $chosen = DB::table('match')->whereIn('id', array_column($places, 'match'))->pluck('volunteer_team', 'id');

        return array_map(fn (array $place) => $place + ['team' => ((int) $chosen->get($place['match'])) ?: null], $places);
    }

    private function planId(Event $event): ?int
    {
        $id = DB::table('plan')->where('event', $event->id)->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }
}
