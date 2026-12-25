<?php

namespace App\Services;

use App\Enums\FirstProgram as ProgramEnum;
use App\Models\Event;
use App\Models\FirstProgram;
use App\Scor\ScorAccessException;
use App\Scor\ScorPublicGame;
use App\Support\ProgramCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Programs whose results are released round by round:
 * Challenge (SCORE in Contao, loaded separately) and Future 8+ (SCORE in FLOW).
 */
class CockpitResultsService
{
    public function __construct(
        private ScorPublicGame $publicGame,
        private RoundProgressService $progress,
        private RoundAutoRelease $autoRelease,
    ) {}

    /**
     * The last Future round is left out: it is not released from a Cockpit.
     *
     * @return array{auto_release: bool, challenge: array<string, mixed>|null, future: array<string, mixed>|null}
     */
    public function sections(Event $event): array
    {
        $programs = DB::table('event_program')
            ->where('event', $event->id)
            ->pluck('first_program')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'auto_release' => $this->autoRelease->isOn($event),
            'challenge' => in_array(ProgramEnum::CHALLENGE->value, $programs, true)
                ? $this->head(ProgramEnum::CHALLENGE)
                : null,
            'future' => in_array(ProgramEnum::FUTURE_8->value, $programs, true)
                ? $this->head(ProgramEnum::FUTURE_8) + $this->withProgress($event, $this->futureRounds($event))
                : null,
        ];
    }

    /**
     * Takes back every release; the scores and the switch for the automatic release stay.
     * With the switch on, rounds that are already finished go public again.
     */
    public function withdraw(Event $event): void
    {
        DB::table('contao_public_rounds')->where('event_id', $event->id)->delete();

        $this->publicGame->resetRoundsBeforeLast($event->id);
    }

    /** Switching on starts afresh: rounds hidden by hand are up to the automatic release again. */
    public function setAutoRelease(Event $event, bool $enabled): void
    {
        DB::transaction(function () use ($event, $enabled) {
            DB::table('event')->where('id', $event->id)->update(['results_auto_release' => $enabled]);
            $event->results_auto_release = $enabled;
            if (! $enabled) {
                return;
            }
            foreach (['vr1', 'vr2', 'vr3', 'vf', 'hf'] as $round) {
                DB::table('contao_public_rounds')->where('event_id', $event->id)->where($round, 0)->update([$round => null]);
            }
            $this->publicGame->forgetHiddenRounds($event->id);
        });
    }

    /**
     * @return array{program_label: string, logo_stem: string|null, sequence: int}
     */
    private function head(ProgramEnum $program): array
    {
        $row = FirstProgram::find($program->value);

        return [
            'program_label' => ProgramCatalog::officialNameHtml($program->value, (string) ($row->name ?? '')),
            'logo_stem' => $row->logo_stem ?? null,
            'sequence' => (int) ($row->sequence ?? 999),
        ];
    }

    /**
     * @param  array<string, mixed>  $future
     * @return array<string, mixed>
     */
    private function withProgress(Event $event, array $future): array
    {
        if ($future['rounds'] === []) {
            return $future;
        }
        $progress = $this->progress->future($event);
        $future['rounds'] = array_map(
            fn (array $round) => $round + ['progress' => $progress[$round['round']] ?? null],
            $future['rounds'],
        );

        return $future;
    }

    /**
     * @return array<string, mixed>
     */
    private function futureRounds(Event $event): array
    {
        try {
            return $this->publicGame->roundsBeforeLast($event->id);
        } catch (ScorAccessException) {
            return ['rounds' => []];
        }
    }
}
