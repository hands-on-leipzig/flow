<?php

namespace App\Services;

use App\Models\EventVolunteerCancellation;
use App\Models\EventVolunteerRoster;
use Carbon\CarbonInterface;

/**
 * A cancellation belongs to one person and one event. The roster entry holds it for people on the roster,
 * event_volunteer_cancellation for everybody else.
 */
class VolunteerCancellationService
{
    /**
     * @return array<int, CarbonInterface> by person id
     */
    public function datesByPerson(int $eventId): array
    {
        $dates = [];
        foreach ([EventVolunteerCancellation::class, EventVolunteerRoster::class] as $model) {
            $rows = $model::query()->where('event', $eventId)->whereNotNull('cancelled_at')->get(['volunteer_person', 'cancelled_at']);
            foreach ($rows as $row) {
                $dates[(int) $row->volunteer_person] = $row->cancelled_at;
            }
        }

        return $dates;
    }

    public function dateFor(int $eventId, int $personId): ?CarbonInterface
    {
        return $this->rosterEntry($eventId, $personId)?->cancelled_at
            ?? EventVolunteerCancellation::query()
                ->where('event', $eventId)
                ->where('volunteer_person', $personId)
                ->first()?->cancelled_at;
    }

    /** Keeps the date of an earlier cancellation. */
    public function record(int $eventId, int $personId): void
    {
        $date = $this->dateFor($eventId, $personId) ?? now();
        $roster = $this->rosterEntry($eventId, $personId);
        if ($roster) {
            $roster->update(['cancelled_at' => $date]);

            return;
        }

        $this->recordOffRoster($eventId, $personId, $date);
    }

    public function withdraw(int $eventId, int $personId): void
    {
        $this->rosterEntry($eventId, $personId)?->update(['cancelled_at' => null]);

        EventVolunteerCancellation::query()
            ->where('event', $eventId)
            ->where('volunteer_person', $personId)
            ->delete();
    }

    /** Takes the person off the roster, but remembers that they called off. */
    public function removeFromRoster(int $eventId, int $personId): void
    {
        $roster = $this->rosterEntry($eventId, $personId);
        if (! $roster) {
            return;
        }

        $date = $roster->cancelled_at;
        $roster->delete();
        if ($date) {
            $this->recordOffRoster($eventId, $personId, $date);
        }
    }

    private function recordOffRoster(int $eventId, int $personId, CarbonInterface $date): void
    {
        EventVolunteerCancellation::updateOrCreate(
            ['event' => $eventId, 'volunteer_person' => $personId],
            ['cancelled_at' => $date],
        );
    }

    private function rosterEntry(int $eventId, int $personId): ?EventVolunteerRoster
    {
        return EventVolunteerRoster::query()
            ->where('event', $eventId)
            ->where('volunteer_person', $personId)
            ->first();
    }
}
