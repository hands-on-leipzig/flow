<?php

namespace App\Services;

use App\Models\Event;
use App\Support\IcsDescription;
use App\Support\IcsText;
use App\Support\PublicSchedulePayload;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Public calendar subscriptions: all events, per program, per country. Built on request from what
 * FLOW already stores and cached for a few minutes. Never asks DRAHT, and nothing has to trigger it.
 */
class CalendarFeedService
{
    public const WINDOW_DAYS = 90;

    public const CACHE_KEY = 'calendar-feed-entries';

    public const CACHE_MINUTES = 10;

    public const ALL = 'all';

    private const COUNTRIES = ['de' => 'Deutschland', 'at' => 'Österreich', 'ch' => 'Schweiz'];

    public function __construct(
        private readonly EventTitleService $titles,
        private readonly EventPublicInfoService $info,
        private readonly ImportantTimesService $times,
    ) {}

    /**
     * All feeds in display order. Program postfixes come from m_first_program.ics_postfix.
     *
     * @return list<array{key: string, type: string, name: string, program_id: ?int, url: string}>
     */
    public function listFeeds(string $baseUrl): array
    {
        $base = rtrim($baseUrl, '/').'/api/calendar';
        $feeds = [['key' => self::ALL, 'type' => 'all', 'name' => 'Alle Veranstaltungen', 'program_id' => null, 'url' => $base.'.ics']];

        $programs = DB::table('m_first_program')->orderBy('sequence')->orderBy('id')
            ->get(['id', 'ics_postfix', 'display_name', 'name']);
        foreach ($programs as $program) {
            $key = strtolower(trim((string) $program->ics_postfix));
            if ($key === '' || $key === self::ALL || isset(self::COUNTRIES[$key])) {
                continue;
            }
            $feeds[] = [
                'key' => $key,
                'type' => 'program',
                'name' => trim((string) ($program->display_name ?: $program->name)),
                'program_id' => (int) $program->id,
                'url' => $base.'/'.$key.'.ics',
            ];
        }
        foreach (self::COUNTRIES as $key => $name) {
            $feeds[] = ['key' => $key, 'type' => 'country', 'name' => $name, 'program_id' => null, 'url' => $base.'/'.$key.'.ics'];
        }

        return $feeds;
    }

    /** @return array{key: string, type: string, name: string, program_id: ?int, url: string}|null */
    public function findFeed(string $key, string $baseUrl = ''): ?array
    {
        $key = strtolower(trim($key));
        foreach ($this->listFeeds($baseUrl) as $feed) {
            if ($feed['key'] === $key) {
                return $feed;
            }
        }

        return null;
    }

    /**
     * The .ics text.
     *
     * @param  array{key: string, type: string, name: string, program_id: ?int}  $feed
     */
    public function body(array $feed): string
    {
        $name = IcsText::CALNAME_ALL.($feed['type'] === 'all' ? '' : ' — '.$feed['name']);

        return IcsText::calendar($name, array_column($this->entriesFor($feed), 'vevent'), self::environmentLabel());
    }

    /**
     * @param  array{key: string, type: string, program_id: ?int}  $feed
     * @return list<array<string, mixed>>
     */
    public function entriesFor(array $feed): array
    {
        return array_values(array_filter($this->entries(), fn (array $entry): bool => match ($feed['type']) {
            'program' => in_array($feed['program_id'], $entry['program_ids'], true),
            'country' => $entry['country'] === $feed['key'],
            default => true,
        }));
    }

    /**
     * Every entry of the window (future plus WINDOW_DAYS back), by date.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        return Cache::remember(self::cacheKey(), now()->addMinutes(self::CACHE_MINUTES), fn (): array => $this->build());
    }

    /** Entries carry host and links, and installations can share the cache table (laptop and Dev). */
    public static function cacheKey(): string
    {
        return self::CACHE_KEY.':'.sha1(implode('|', [self::uidHost(), self::vanityBase(), self::environmentLabel()]));
    }

    /**
     * A DRAHT sync run with the wrong season stores the same DRAHT events once more under that season.
     * Only the newest season counts, so an event goes when all its DRAHT ids exist in a newer one.
     *
     * @param  Collection<int, Event>  $events
     * @return Collection<int, Event>
     */
    private function withoutOlderCopies(Collection $events): Collection
    {
        $drahtIds = fn (Event $event) => $event->programs->pluck('draht_id')->filter();
        $newest = DB::table('event_program')->join('event', 'event.id', '=', 'event_program.event')
            ->whereIn('event_program.draht_id', $events->flatMap($drahtIds)->unique()->values()->all())
            ->whereNotNull('event.slug')->where('event.slug', '!=', '')
            ->groupBy('event_program.draht_id')
            ->selectRaw('event_program.draht_id, max(event.season) as season')
            ->pluck('season', 'draht_id');

        return $events->reject(function (Event $event) use ($drahtIds, $newest): bool {
            $ids = $drahtIds($event);

            return $ids->isNotEmpty() && $ids->every(fn ($id): bool => (int) $newest[$id] > (int) $event->season);
        })->values();
    }

    /** @return list<array<string, mixed>> */
    private function build(): array
    {
        $events = Event::query()->with('programs.firstProgram')
            ->whereNotNull('slug')->where('slug', '!=', '')
            ->where('date', '>=', Carbon::today()->subDays(self::WINDOW_DAYS)->toDateString())
            ->orderBy('date')->orderBy('id')
            ->get();
        $events = $this->withoutOlderCopies($events);
        $ids = $events->modelKeys();
        $infos = DB::table('event_public_info')->whereIn('event', $ids)->get()->keyBy('event');
        // The last row per event wins, as in Publication::levelOf.
        $levels = DB::table('publication')->whereIn('event', $ids)
            ->orderBy('last_change')->orderBy('id')->pluck('level', 'event');

        $entries = [];
        foreach ($events as $event) {
            try {
                $entries[] = $this->entry($event, $infos->get($event->id), (int) ($levels[$event->id] ?? 1));
            } catch (\Throwable $e) {
                // One broken event must neither stop the others nor vanish from the calendars.
                Log::error('Calendar entry reduced to the basics', ['event_id' => $event->id, 'error' => $e->getMessage()]);
                $entries[] = $this->basicEntry($event, $infos->get($event->id));
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private function entry(Event $event, ?object $row, int $level): array
    {
        $data = $this->info->decode($row->data ?? null);
        $plan = null;
        if ($level >= 3) {
            $plan = $this->times->forEvent((int) $event->id);
            $plan = isset($plan['error']) ? null : $plan;
        }
        $payload = PublicSchedulePayload::from($event, $data, $level, $plan);
        $names = $event->programs->map(fn ($program) => (string) ($program->official_name ?: $program->display_name ?: $program->name))->all();
        $url = $this->publicEventUrl($event);
        $description = IcsDescription::fromPublicPayload($payload, $url, $names);
        $title = $this->titles->getEventTitleLong($event);

        // Host and environment stay out, so installations sharing a database agree on the hash.
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        $hash = sha1(json_encode([
            $title, (string) $event->date, (int) $event->days, $data['address'], $path,
            IcsDescription::fromPublicPayload($payload, $path, $names),
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        [$sequence, $changedAt] = $this->revision((int) $event->id, $row, $hash);

        return $this->assemble($event, $title, $description, $data['address'], $url, $sequence, $changedAt) + [
            'level' => $level,
            'fetched_at' => $this->iso($row->fetched_at ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function basicEntry(Event $event, ?object $row): array
    {
        $changedAt = Carbon::parse($row->ics_changed_at ?? now(), 'UTC');
        $url = $this->publicEventUrl($event);

        return $this->assemble($event, (string) $event->name, '', null, $url, (int) ($row->ics_sequence ?? 0), $changedAt) + [
            'level' => null,
            'fetched_at' => $this->iso($row->fetched_at ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function assemble(Event $event, string $title, string $description, ?string $location, ?string $url, int $sequence, Carbon $changedAt): array
    {
        $start = Carbon::parse((string) $event->date)->startOfDay();

        return [
            'event_id' => (int) $event->id,
            'regional_partner_id' => $event->regional_partner !== null ? (int) $event->regional_partner : null,
            'title' => $title,
            'date' => $start->toDateString(),
            'days' => max(1, (int) $event->days),
            'location' => $location,
            'country' => $event->country,
            'program_ids' => $event->programs->pluck('first_program')->map(fn ($id) => (int) $id)->values()->all(),
            'description' => $description,
            'url' => $url,
            'changed_at' => $changedAt->toIso8601String(),
            'vevent' => IcsText::vevent([
                'eventId' => (int) $event->id,
                'host' => self::uidHost(),
                'title' => $title,
                'start' => $start,
                'days' => max(1, (int) $event->days),
                'stamp' => $changedAt,
                'sequence' => $sequence,
                'description' => $description,
                'location' => $location,
                'url' => $url,
                'cancelled' => false,
                'environmentLabel' => self::environmentLabel(),
            ]),
        ];
    }

    /**
     * Sequence and time of the last content change. Only updates rows that exist: an insert would
     * have to wait for an event locked by the DRAHT sync.
     *
     * @return array{0: int, 1: Carbon}
     */
    private function revision(int $eventId, ?object $row, string $hash): array
    {
        $sequence = (int) ($row->ics_sequence ?? 0);
        if ($row !== null && $row->ics_hash === $hash && $row->ics_changed_at !== null) {
            return [$sequence, Carbon::parse($row->ics_changed_at, 'UTC')];
        }

        $now = Carbon::now('UTC')->startOfSecond();
        if ($row === null) {
            return [$sequence, $now];
        }
        DB::table('event_public_info')->where('event', $eventId)->where('ics_sequence', $sequence)
            ->update(['ics_hash' => $hash, 'ics_sequence' => $sequence + 1, 'ics_changed_at' => $now]);

        return [$sequence + 1, $now];
    }

    private function iso(mixed $time): ?string
    {
        return $time !== null ? Carbon::parse($time, 'UTC')->toIso8601String() : null;
    }

    public static function environmentLabel(): ?string
    {
        $env = strtolower((string) config('app.env'));
        if ($env === 'production' || $env === 'prod') {
            return null;
        }
        if ($env === 'testing' || $env === 'test') {
            return 'TEST';
        }

        $host = strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?? ''));
        if (str_contains($host, 'dev.flow.') || $host === 'dev.flow.hands-on-technology.org') {
            return 'DEV';
        }
        if (str_contains($host, 'test.flow.') || $host === 'test.flow.hands-on-technology.org') {
            return 'TEST';
        }
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return 'LOCAL';
        }

        return 'DEV';
    }

    /**
     * Abo-URL host. Vanity public_url (handson.tools and its subdomains) wins;
     * a laptop keeps the request host, because Vite does not serve the ICS.
     */
    public static function subscriptionBase(string $requestBase): string
    {
        return self::vanityBase() ?? rtrim($requestBase, '/');
    }

    public static function uidHost(): string
    {
        $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?? '');
        $host = strtolower(trim($host));

        return $host !== '' ? $host : 'localhost';
    }

    /**
     * Text and URL use the public vanity host. The stored link keeps its path,
     * including a past-season year prefix. UID stays on the FLOW host.
     */
    private function publicEventUrl(Event $event): ?string
    {
        $link = trim((string) $event->link);
        $base = self::vanityBase();
        if ($base === null) {
            return $link !== '' ? $link : null;
        }

        $path = $link !== '' ? (string) (parse_url($link, PHP_URL_PATH) ?? '') : '';
        if ($path === '' || $path === '/') {
            $slug = trim((string) $event->slug);
            $path = $slug !== '' ? '/'.$slug : '';
        }
        if ($path === '' || ! str_starts_with($path, '/')) {
            return $link !== '' ? $link : null;
        }

        return $base.$path;
    }

    private static function vanityBase(): ?string
    {
        $public = rtrim((string) config('app.public_url', ''), '/');
        $host = strtolower((string) (parse_url($public, PHP_URL_HOST) ?? ''));
        if ($host === 'handson.tools' || str_ends_with($host, '.handson.tools')) {
            return $public;
        }

        return null;
    }
}
