<?php

namespace App\Services;

use App\Models\Event;
use App\Support\PublicHelperSearchPayload;
use Carbon\Carbon;

/**
 * Public catalog of current-season events for Hero, with volunteer needs when published.
 */
class PublicVolunteerOpeningsService
{
    public function __construct(
        private readonly EventSlugService $slugs,
        private readonly EventTitleService $eventTitles,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $seasonId = SeasonService::currentSeasonId();
        $today = Carbon::today();

        $events = Event::query()
            ->with(['regionalPartner', 'programs'])
            ->where('season', $seasonId)
            ->orderBy('date')
            ->orderBy('name')
            ->get();

        if ($events->isEmpty()) {
            return [];
        }

        $out = [];
        foreach ($events as $event) {
            if (! $this->isUpcomingOrCurrent($event, $today)) {
                continue;
            }

            $helperSearch = null;
            if ((bool) $event->public_helper_search) {
                $helperSearch = PublicHelperSearchPayload::forEvent($event);
            }

            $out[] = $this->serialize($event, $helperSearch);
        }

        return $out;
    }

    private function isUpcomingOrCurrent(Event $event, Carbon $today): bool
    {
        if (! $event->date) {
            return false;
        }
        $start = Carbon::parse($event->date)->startOfDay();
        if (! $start->isValid()) {
            return false;
        }
        $days = max((int) ($event->days ?: 1), 1);
        $end = $start->copy()->addDays($days - 1)->endOfDay();

        return ! $end->lt($today);
    }

    /**
     * @param  array{scopes?: list<array{roles?: list<string>}>}  $helperSearch
     */
    private function hasOpenRoles(array $helperSearch): bool
    {
        foreach ($helperSearch['scopes'] ?? [] as $scope) {
            if (! empty($scope['roles'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{scopes: list<mixed>}|null  $helperSearch
     * @return array<string, mixed>
     */
    private function serialize(Event $event, ?array $helperSearch): array
    {
        $slug = trim((string) $event->slug);

        // The registry owns the URL rules (season year, public base), so the stored link
        // is only a shortcut for the common case.
        $publicUrl = trim((string) $event->link);
        if ($publicUrl === '') {
            $publicUrl = $this->slugs->url($event) ?? $this->slugs->base();
        }

        return $this->eventTitles->withTitles([
            'id' => (int) $event->id,
            'name' => $event->name,
            'slug' => $slug !== '' ? $slug : null,
            'date' => $event->date,
            'days' => max((int) ($event->days ?: 1), 1),
            'partner' => $event->regionalPartner?->name,
            'region' => $event->regionalPartner?->region,
            'public_url' => $publicUrl,
            'seeking' => $helperSearch !== null && $this->hasOpenRoles($helperSearch),
            'helper_search' => $helperSearch,
            'draht_ids' => $this->drahtIds($event),
            'draht_programs' => $this->drahtPrograms($event),
        ], $event);
    }

    /**
     * JOIN venues are keyed by DRAHT event id; Explore and Challenge can share one FLOW event.
     *
     * @return list<int>
     */
    private function drahtIds(Event $event): array
    {
        return $event->programs
            ->pluck('draht_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Which program each DRAHT id stands for, so a venue shows only the roles of its own
     * program (plus cross and local), not the ones of the other program in the same FLOW event.
     *
     * @return list<array{draht_id: int, program_id: int|null}>
     */
    private function drahtPrograms(Event $event): array
    {
        return $event->programs
            ->filter(fn ($program) => (int) $program->draht_id > 0)
            ->unique(fn ($program) => (int) $program->draht_id)
            ->map(fn ($program) => [
                'draht_id' => (int) $program->draht_id,
                'program_id' => (int) $program->first_program > 0 ? (int) $program->first_program : null,
            ])
            ->values()
            ->all();
    }
}
