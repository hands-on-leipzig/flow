<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * How much the calendar feeds are used. A random token in the link stands for one subscription.
 * Neither who created it nor who fetches it is stored, and no IP or browser details.
 */
class CalendarUsageService
{
    /** Active: fetched on at least this many days, the last time within ACTIVE_DAYS. */
    public const MIN_DAYS_SEEN = 2;

    public const ACTIVE_DAYS = 30;

    public const WEEKS = 12;

    private const KEEP_MONTHS = 12;

    /** Order matters: Outlook and Google also call themselves Mozilla. */
    private const APPS = [
        'google' => '/google/i',
        'outlook' => '/outlook|microsoft|office/i',
        'apple' => '/dataaccessd|calendaragent|accountsd|remindd|ical\/|macos|ios\//i',
        'browser' => '/mozilla/i',
    ];

    public function createToken(string $feed): string
    {
        $this->deleteUnused();
        $token = Str::random(24);
        DB::table('s_calendar_subscription')->insert([
            'token' => $token,
            'feed' => $feed,
            'created_on' => $this->today()->toDateString(),
        ]);

        return $token;
    }

    /** Never throws: counting must not disturb the calendar. */
    public function record(string $feed, ?string $token, ?string $userAgent): void
    {
        try {
            $app = self::app($userAgent);
            $today = $this->today()->toDateString();
            $known = $token !== null && $token !== '' && $this->seen($feed, $token, $app, $today);

            DB::table('s_calendar_access')->upsert(
                [['access_date' => $today, 'feed' => $feed, 'app' => $app, 'with_token' => $known, 'count' => 1]],
                ['access_date', 'feed', 'app', 'with_token'],
                ['count' => DB::raw('s_calendar_access.count + 1')]
            );
        } catch (\Throwable $e) {
            Log::warning('Calendar request not counted', ['feed' => $feed, 'error' => $e->getMessage()]);
        }
    }

    public static function app(?string $userAgent): string
    {
        foreach (self::APPS as $app => $pattern) {
            if (preg_match($pattern, (string) $userAgent) === 1) {
                return $app;
            }
        }

        return 'other';
    }

    /**
     * Numbers per feed for the admin page.
     *
     * @return array<string, array{subscriptions: int, requests: int, requests_without_token: int, weeks: list<array<string, mixed>>}>
     */
    public function numbers(): array
    {
        $today = $this->today();
        $since = $today->copy()->subDays(self::ACTIVE_DAYS - 1)->toDateString();
        $firstWeek = $today->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(self::WEEKS - 1);
        $out = [];
        $feed = static function (string $key) use (&$out, $firstWeek): void {
            if (isset($out[$key])) {
                return;
            }
            $weeks = [];
            for ($i = 0; $i < self::WEEKS; $i++) {
                $week = $firstWeek->copy()->addWeeks($i)->toDateString();
                $weeks[$week] = ['week' => $week, 'new' => 0, 'requests' => []];
            }
            $out[$key] = ['subscriptions' => 0, 'requests' => 0, 'requests_without_token' => 0, 'weeks' => $weeks];
        };
        $week = static fn (string $date): string => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();

        $rows = DB::table('s_calendar_access')
            ->where('access_date', '>=', min($since, $firstWeek->toDateString()))->get();
        foreach ($rows as $row) {
            $feed($row->feed);
            $date = substr((string) $row->access_date, 0, 10);
            if ($date >= $since) {
                $out[$row->feed]['requests'] += (int) $row->count;
                $out[$row->feed]['requests_without_token'] += $row->with_token ? 0 : (int) $row->count;
            }
            if (isset($out[$row->feed]['weeks'][$week($date)])) {
                $apps = &$out[$row->feed]['weeks'][$week($date)]['requests'];
                $apps[$row->app] = ($apps[$row->app] ?? 0) + (int) $row->count;
                unset($apps);
            }
        }

        // A link counts as new subscription once it turned out to be one, in the week it was created.
        $subscriptions = DB::table('s_calendar_subscription')
            ->where('days_seen', '>=', self::MIN_DAYS_SEEN)->get(['feed', 'created_on', 'last_seen_on']);
        foreach ($subscriptions as $row) {
            $feed($row->feed);
            $out[$row->feed]['subscriptions'] += (int) (substr((string) $row->last_seen_on, 0, 10) >= $since);
            $created = $week((string) $row->created_on);
            if (isset($out[$row->feed]['weeks'][$created])) {
                $out[$row->feed]['weeks'][$created]['new']++;
            }
        }

        return array_map(
            static fn (array $numbers): array => ['weeks' => array_values(array_map(
                static fn (array $week): array => ['requests' => (object) $week['requests']] + $week,
                $numbers['weeks']
            ))] + $numbers,
            $out
        );
    }

    /** Whether the token belongs to this feed. Counts the day once. */
    private function seen(string $feed, string $token, string $app, string $today): bool
    {
        $link = DB::table('s_calendar_subscription')->where('token', $token)->where('feed', $feed);
        if (! (clone $link)->exists()) {
            return false;
        }
        $link->where(fn ($query) => $query->whereNull('last_seen_on')->orWhere('last_seen_on', '<', $today))
            ->update(['last_seen_on' => $today, 'app' => $app, 'days_seen' => DB::raw('days_seen + 1')]);

        return true;
    }

    private function deleteUnused(): void
    {
        DB::table('s_calendar_subscription')
            ->whereRaw('COALESCE(last_seen_on, created_on) < ?', [$this->today()->subMonths(self::KEEP_MONTHS)->toDateString()])
            ->delete();
    }

    private function today(): Carbon
    {
        return Carbon::today('Europe/Berlin');
    }
}
