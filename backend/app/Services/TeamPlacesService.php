<?php

namespace App\Services;

use App\Exceptions\PlaceNotSearchedException;
use App\Support\CountryCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Looks for the towns of all teams of the season ahead of time, so that the map of teams finds them stored. */
class TeamPlacesService
{
    /** A browser asks again and again; each time the search runs this long. */
    private const BUDGET_SECONDS = 8.0;

    public function __construct(private readonly GeocodeService $geocode) {}

    /**
     * @return array{season: ?string, total: int, found: int, missing: int, unknown: list<array{name: string, events: list<string>}>, paused_until: ?string}
     */
    public function summary(): array
    {
        $towns = $this->towns();
        $unknown = [];
        $found = 0;
        $missing = 0;
        foreach ($towns as $town) {
            $point = $this->look($town, cacheOnly: true);
            if ($point === null) {
                $missing++;
            } elseif ($point === false) {
                $unknown[] = ['name' => $town['name'], 'events' => $town['events']];
            } else {
                $found++;
            }
        }

        return [
            'season' => DB::table('m_season')->where('id', SeasonService::currentSeasonId())->value('name'),
            'total' => $towns->count(),
            'found' => $found,
            'missing' => $missing,
            'unknown' => $unknown,
            'paused_until' => $this->geocode->pausedUntil()?->toIso8601String(),
        ];
    }

    /** Searches some of the missing towns. */
    public function search(): void
    {
        $missing = $this->towns()->filter(fn (array $town) => $this->look($town, cacheOnly: true) === null);
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        // In any order, so that no single name can hold up the others.
        foreach ($missing->shuffle() as $town) {
            if (microtime(true) >= $deadline || $this->geocode->pausedUntil() !== null) {
                return;
            }
            $this->look($town, cacheOnly: false);
        }
    }

    /** The place, false if there is none with this name, null if nobody knows yet. */
    private function look(array $town, bool $cacheOnly): array|false|null
    {
        try {
            return $this->geocode->city($town['name'], null, $town['country'], $cacheOnly) ?? false;
        } catch (PlaceNotSearchedException) {
            return null;
        }
    }

    /**
     * Every town once; the country of the event matters only where the search covers it on top of the usual ones.
     *
     * @return Collection<int, array{name: string, country: ?string, events: list<string>}>
     */
    private function towns(): Collection
    {
        $towns = DB::table('team')
            ->join('event', 'event.id', '=', 'team.event')
            ->where('event.season', SeasonService::currentSeasonId())
            ->whereNotNull('team.location')
            ->orderBy('team.location')
            ->get(['team.location', 'event.name as event', 'event.country'])
            ->filter(fn (object $team) => trim($team->location) !== '')
            ->groupBy(fn (object $team) => mb_strtolower(trim($team->location)).'|'.GeocodeService::teamCountries(CountryCode::normalize($team->country)))
            ->map(fn (Collection $teams) => [
                'name' => trim($teams[0]->location),
                'country' => $teams[0]->country,
                'events' => $teams->pluck('event')->unique()->values()->all(),
            ])
            ->values();
        foreach ($towns->groupBy('country') as $country => $group) {
            $this->geocode->remember($group->pluck('name'), $country ?: null);
        }

        return $towns;
    }
}
