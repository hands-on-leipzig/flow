<?php

namespace App\Support;

use App\Enums\FirstProgram;
use App\Models\Event;
use App\Scor\ScorLifecycle;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * When a team name is fixed and only a FLOW admin may still change it.
 *
 * Challenge: once the competition exists in Contao (hot_tournament for the event's Contao region),
 * because Contao shows the names from then on.
 * Future: once scoring has started, meaning the playground is over and SCORE holds a saved sheet
 * for the event. Opening a sheet stores nothing, so only a saved one counts.
 * The lock applies to the whole event, not per team.
 */
class TeamNameLock
{
    public const CHALLENGE = 'Der Challenge-Wettbewerb ist in Contao angelegt. Teamnamen sind ab jetzt fest.';

    public const FUTURE = 'Die Wertung in SCORE hat begonnen. Teamnamen sind ab jetzt fest.';

    public function __construct(private readonly ScorLifecycle $lifecycle) {}

    /**
     * Reason per first_program id of every program whose names are fixed.
     *
     * @return array<int, string>
     */
    public function reasonsForEvent(Event $event): array
    {
        $event->loadMissing('programs');
        $reasons = [];

        foreach ($event->programs as $program) {
            $programId = (int) ($program->first_program ?? 0);
            $reason = $this->reasonFor($event, $programId);
            if ($reason !== null) {
                $reasons[$programId] = $reason;
            }
        }

        return $reasons;
    }

    public function reasonFor(Event $event, int $firstProgramId): ?string
    {
        return match (FirstProgram::tryFrom($firstProgramId)) {
            FirstProgram::CHALLENGE => $this->challengeCreated($event) ? self::CHALLENGE : null,
            FirstProgram::FUTURE_5, FirstProgram::FUTURE_8 => $this->futureStarted($event) ? self::FUTURE : null,
            default => null,
        };
    }

    protected function challengeCreated(Event $event): bool
    {
        $contaoId = ProgramCatalog::contaoId($event, FirstProgram::CHALLENGE->value);
        if (! $contaoId) {
            return false;
        }

        try {
            // Contao writes a blank row (tstamp 0) as soon as "new" is clicked; only a saved one counts.
            return DB::connection('contao')
                ->table('hot_tournament')
                ->where('region', $contaoId)
                ->where('tstamp', '>', 0)
                ->exists();
        } catch (Exception $e) {
            Log::warning("Team name lock: Contao not reachable for event {$event->id}: ".$e->getMessage());

            return false;
        }
    }

    protected function futureStarted(Event $event): bool
    {
        if (! Schema::hasTable('scor_sheet') || $this->lifecycle->playground((int) $event->id)) {
            return false;
        }

        return DB::table('scor_sheet')->where('event', $event->id)->exists();
    }
}
