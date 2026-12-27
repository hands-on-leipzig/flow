<?php

namespace App\Services;

use App\Models\Event;
use Illuminate\Support\Facades\DB;

/**
 * "Alles zurücksetzen" in the Cockpit, e.g. after a dry run.
 *
 * Shifted times stay: nothing records what was shifted. Slide shows per screen, PIN and access
 * are preparation and stay as well.
 */
class CockpitResetService
{
    public function __construct(
        private CockpitStagePresentationService $stagePresentations,
        private CockpitResultsService $results,
        private NoShowService $noShows,
        private CockpitVolunteerService $volunteers,
    ) {}

    /** @param bool $attendance Also drop what Check-In and Cockpit recorded about teams and helpers. */
    public function reset(Event $event, bool $attendance): void
    {
        DB::transaction(function () use ($event, $attendance) {
            $this->stagePresentations->reset($event);
            $this->results->withdraw($event);
            $this->volunteers->withdraw($event);
            if ($attendance) {
                $this->noShows->reset($event);
            }
        });
    }
}
