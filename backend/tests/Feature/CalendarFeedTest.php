<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Http\Middleware\EnsureFlowAdmin;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Services\CalendarFeedService;
use App\Services\CalendarUsageService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CalendarFeedTest extends TestCase
{
    private const TABLES = [
        's_calendar_access', 's_calendar_subscription', 'event_public_info', 'activity', 'activity_group',
        'm_activity_type_detail', 'extra_block', 'plan', 'publication', 'event_program', 'event', 'm_first_program',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Calendar feed tests require sqlite.');
        }
        config([
            'app.env' => 'production',
            'app.url' => 'https://flow.hands-on-technology.org',
            'app.public_url' => 'https://handson.tools',
        ]);
        Carbon::setTestNow('2027-01-01 10:00:00');
        Cache::flush();
        $this->createSchema();

        // Reading a calendar never asks DRAHT.
        Http::preventStrayRequests();
        $this->mock(DrahtController::class, fn ($mock) => $mock->shouldReceive('fetchScheduleData')->never());

        $this->addEvent(1, 'Aachen', '2027-01-30', [3], 'de');
        $this->addEvent(2, 'Wien', '2027-02-06', [2], 'at');
    }

    protected function tearDown(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }

    public function test_entry_has_stable_uid_place_teams_and_link(): void
    {
        $ics = $this->ics();

        $this->assertStringContainsString("UID:event-1@flow.hands-on-technology.org\n", $ics);
        $this->assertStringContainsString("SUMMARY:Challenge Event Aachen\n", $ics);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20270130\nDTEND;VALUE=DATE:20270131\n", $ics);
        $this->assertStringContainsString("LOCATION:Halle Süd\\, 52062 Aachen\n", $ics);
        $this->assertStringContainsString('12 · Müllers Bäcker · Schule', $ics);
        $this->assertStringContainsString("URL:https://handson.tools/aachen\n", $ics);
        $this->assertStringContainsString("TRANSP:TRANSPARENT\n", $ics);
        $this->assertStringNotContainsString('@example.org', $ics);
        $this->assertTrue(mb_check_encoding($ics, 'UTF-8'));
    }

    public function test_published_level_decides_about_times_and_preview_does_not(): void
    {
        $this->addTimes(1);
        DB::table('event')->where('id', 1)->update(['publication_preview_level' => 4]);
        $this->assertStringNotContainsString('Eröffnung', $this->ics());

        DB::table('publication')->insert([
            ['event' => 1, 'level' => 4, 'last_change' => '2026-12-01 10:00:00'],
            ['event' => 1, 'level' => 3, 'last_change' => '2026-12-02 10:00:00'],
        ]);
        $ics = $this->freshIcs();
        $this->assertStringContainsString('09:00 · Eröffnung', $ics);
        $this->assertStringNotContainsString('Online-Zeitplan', $ics);

        DB::table('publication')->insert(['event' => 1, 'level' => 4, 'last_change' => '2026-12-03 10:00:00']);
        $this->assertStringContainsString('Online-Zeitplan: https://handson.tools/aachen', $this->freshIcs());

        DB::table('publication')->insert(['event' => 1, 'level' => 1, 'last_change' => '2026-12-04 10:00:00']);
        $this->assertStringNotContainsString('Eröffnung', $this->freshIcs());
    }

    public function test_programs_and_countries_have_their_own_calendar(): void
    {
        $this->assertStringContainsString('Aachen', $this->ics('/challenge'));
        $this->assertStringNotContainsString('Wien', $this->ics('/challenge'));
        $this->assertStringContainsString('Wien', $this->ics('/AT'));
        $this->assertStringNotContainsString('Event Aachen', $this->ics('/at'));
        $this->assertStringNotContainsString('BEGIN:VEVENT', $this->ics('/ch'));
        $this->get('/api/calendar/unknown.ics')->assertNotFound();
    }

    public function test_sequence_only_rises_when_the_content_changes(): void
    {
        $this->assertSame([1 => 6, 2 => 6], $this->sequences());
        $first = $this->ics();
        Carbon::setTestNow('2027-01-02 10:00:00');
        $this->assertSame($first, $this->freshIcs());

        // Another installation on the same database has another host, not another content.
        config(['app.env' => 'local', 'app.url' => 'http://localhost', 'app.public_url' => 'https://dev.handson.tools']);
        $this->freshIcs();
        $this->assertSame([1 => 6, 2 => 6], DB::table('event_public_info')->pluck('ics_sequence', 'event')->all());

        DB::table('event')->where('id', 1)->update(['date' => '2027-03-13']);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20270313', $this->freshIcs());
        $this->assertEquals([1 => 7, 2 => 6], $this->sequences());
    }

    public function test_deleted_and_old_events_and_events_without_link_disappear(): void
    {
        $etag = $this->get('/api/calendar.ics')->headers->get('ETag');
        DB::table('event')->where('id', 1)->delete();
        DB::table('event')->where('id', 2)->update(['date' => '2026-10-03']);
        Cache::flush();
        $response = $this->get('/api/calendar.ics', ['If-None-Match' => $etag]);
        $response->assertOk();
        $this->assertStringNotContainsString('Event Aachen', $response->getContent());
        $this->assertStringContainsString('Wien', $response->getContent());

        DB::table('event')->where('id', 2)->update(['date' => '2026-10-02']);
        $this->assertStringNotContainsString('Wien', $this->freshIcs());
        DB::table('event')->where('id', 2)->update(['date' => '2027-02-06', 'slug' => null]);
        $this->assertStringNotContainsString('Wien', $this->freshIcs());
    }

    public function test_event_without_stored_draht_state_is_listed_and_no_row_is_created(): void
    {
        DB::table('event_public_info')->where('event', 1)->delete();
        $this->assertStringContainsString('SUMMARY:Challenge Event Aachen', $this->ics());
        $this->assertSame(1, DB::table('event_public_info')->count());
    }

    public function test_one_broken_event_keeps_its_basics_and_does_not_stop_the_others(): void
    {
        DB::table('publication')->insert(['event' => 1, 'level' => 3, 'last_change' => '2026-12-02 10:00:00']);
        Schema::drop('plan');

        $ics = $this->ics();
        $this->assertStringContainsString("SUMMARY:Aachen\n", $ics);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20270130', $ics);
        $this->assertStringContainsString('SUMMARY:Explore Event Wien', $ics);
    }

    public function test_headers_and_not_modified(): void
    {
        $first = $this->get('/api/calendar.ics')->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertHeaderMissing('Last-Modified');
        $this->get('/api/calendar.ics', ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);
    }

    public function test_installations_sharing_the_cache_keep_their_own_entries(): void
    {
        config(['app.url' => 'http://localhost:5666']);
        $this->assertStringContainsString('@localhost', $this->ics());

        config(['app.url' => 'https://dev.flow.hands-on-technology.org']);
        $dev = $this->ics();
        $this->assertStringContainsString('@dev.flow.hands-on-technology.org', $dev);
        $this->assertStringNotContainsString('@localhost', $dev);
    }

    public function test_short_addresses_on_the_vanity_host_and_the_api_route_without_it(): void
    {
        DB::table('m_first_program')->insert(['id' => 8, 'name' => 'FUTURE_8', 'display_name' => 'Future 8+', 'ics_postfix' => 'future_8', 'sequence' => 3]);
        $service = app(CalendarFeedService::class);
        foreach (['https://handson.tools', 'https://test.handson.tools', 'https://dev.handson.tools'] as $host) {
            config(['app.public_url' => $host]);
            $urls = array_column($service->listFeeds($host), 'url', 'key');
            $this->assertSame($host.'/kalender/alle', $urls['all']);
            $this->assertSame($host.'/kalender/oesterreich', $urls['at']);

            // What the gateway makes of an address has to lead back to the same calendar.
            foreach ($urls as $key => $url) {
                $this->assertSame($key, $service->findFeed(basename($url))['key'] ?? null);
                $this->get('/api/calendar/'.basename($url).'.ics')->assertOk();
            }
        }
        $this->assertSame('future_8', $service->findFeed('future8')['key'] ?? null);
        $this->assertSame('future_8', $service->findFeed('future_8')['key'] ?? null);

        config(['app.public_url' => 'http://localhost:5173']);
        $urls = array_column($service->listFeeds('http://localhost:8000'), 'url', 'key');
        $this->assertSame('http://localhost:8000/api/calendar.ics', $urls['all']);
        $this->assertSame('http://localhost:8000/api/calendar/at.ics', $urls['at']);
    }

    public function test_environment_label_and_subscription_base(): void
    {
        $this->assertNull(CalendarFeedService::environmentLabel());
        config(['app.env' => 'local', 'app.url' => 'https://dev.flow.hands-on-technology.org']);
        $this->assertSame('DEV', CalendarFeedService::environmentLabel());
        $this->assertSame('https://handson.tools', CalendarFeedService::subscriptionBase('http://localhost:8000'));
        config(['app.public_url' => 'http://localhost:5173']);
        $this->assertSame('http://localhost:8000', CalendarFeedService::subscriptionBase('http://localhost:8000/'));
    }

    public function test_a_subscription_counts_from_the_second_day_until_it_falls_silent(): void
    {
        $usage = app(CalendarUsageService::class);
        $token = $usage->createToken('challenge');
        $active = fn (string $feed): int => $usage->numbers()[$feed]['subscriptions'] ?? 0;

        $usage->record('challenge', $token, 'iOS/18.0 dataaccessd/1.0');
        $usage->record('challenge', $token, 'iOS/18.0 dataaccessd/1.0');
        $this->assertSame(0, $active('challenge'));

        Carbon::setTestNow('2027-01-02 10:00:00');
        $usage->record('challenge', $token, 'iOS/18.0 dataaccessd/1.0');
        $this->assertSame(1, $active('challenge'));
        $this->assertSame(0, $active('explore'));
        $this->assertSame(1, array_sum(array_column($usage->numbers()['challenge']['weeks'], 'new')));

        Carbon::setTestNow('2027-01-31 10:00:00');
        $this->assertSame(1, $active('challenge'));
        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->assertSame(0, $active('challenge'));

        Carbon::setTestNow('2028-01-03 10:00:00');
        $usage->createToken('all');
        $this->assertSame(0, DB::table('s_calendar_subscription')->where('token', $token)->count());
    }

    public function test_requests_add_up_per_day_feed_and_app(): void
    {
        $usage = app(CalendarUsageService::class);
        $token = $usage->createToken('challenge');
        $usage->record('all', null, 'Google-Calendar-Importer');
        $usage->record('all', 'invented', 'Google-Calendar-Importer');
        // Right token, wrong calendar.
        $usage->record('all', $token, 'Google-Calendar-Importer');
        $usage->record('challenge', $token, 'Google-Calendar-Importer');

        $this->assertSame(3, (int) DB::table('s_calendar_access')->where('feed', 'all')->value('count'));
        $numbers = $usage->numbers();
        $this->assertSame([3, 3], [$numbers['all']['requests'], $numbers['all']['requests_without_token']]);
        $this->assertSame([1, 0], [$numbers['challenge']['requests'], $numbers['challenge']['requests_without_token']]);
        $this->assertCount(12, $numbers['all']['weeks']);
        $this->assertSame(['google' => 3], (array) $numbers['all']['weeks'][11]['requests']);
    }

    public function test_apps_are_told_apart(): void
    {
        foreach ([
            'Google-Calendar-Importer' => 'google',
            'Mozilla/5.0 (compatible; Google-Calendar)' => 'google',
            'Microsoft Office/16.0 (Windows NT 10.0; Microsoft Outlook 16.0; Pro)' => 'outlook',
            'macOS/15.1 (24B83) dataaccessd/1.0' => 'apple',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/130 Safari/537.36' => 'browser',
            'curl/8.0' => 'other',
            '' => 'other',
        ] as $agent => $app) {
            $this->assertSame($app, CalendarUsageService::app($agent), $agent);
        }
    }

    public function test_requests_are_counted_also_when_not_modified_and_never_disturb_the_calendar(): void
    {
        $token = app(CalendarUsageService::class)->createToken('all');
        $plain = $this->get('/api/calendar.ics');
        $this->assertSame(1, (int) DB::table('s_calendar_access')->sum('count'));
        $this->get('/api/calendar.ics?abo='.$token, ['If-None-Match' => $plain->headers->get('ETag')])->assertStatus(304);
        $this->assertSame(1, (int) DB::table('s_calendar_access')->where('with_token', true)->sum('count'));
        $this->get('/api/calendar.ics?abo[]=x')->assertOk();

        Schema::drop('s_calendar_access');
        $this->get('/api/calendar.ics')->assertOk();
    }

    public function test_usage_tables_hold_nothing_personal(): void
    {
        $this->assertSame(['id', 'access_date', 'feed', 'app', 'with_token', 'count'], Schema::getColumnListing('s_calendar_access'));
        $this->assertSame(['id', 'token', 'feed', 'app', 'created_on', 'last_seen_on', 'days_seen'], Schema::getColumnListing('s_calendar_subscription'));
    }

    public function test_links_are_for_accounts_and_numbers_for_admins(): void
    {
        $this->getJson('/api/calendar-feeds')->assertUnauthorized();
        $this->postJson('/api/calendar-feeds/all/link')->assertUnauthorized();
        $this->getJson('/api/admin/calendar')->assertUnauthorized();

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->getJson('/api/admin/calendar')->assertForbidden();
        $this->assertSame(
            ['all', 'explore', 'challenge', 'de', 'at', 'ch'],
            array_column($this->getJson('/api/calendar-feeds')->assertOk()->json(), 'key')
        );
        $url = $this->postJson('/api/calendar-feeds/challenge/link')->assertOk()->json('url');
        $this->assertMatchesRegularExpression('#^https://handson\.tools/kalender/challenge\?abo=[A-Za-z0-9]{24}$#', $url);
        $this->postJson('/api/calendar-feeds/unknown/link')->assertNotFound();

        $this->withoutMiddleware(EnsureFlowAdmin::class);
        $data = $this->getJson('/api/admin/calendar')->assertOk()->json();
        $this->assertSame([1, 2], $data['feeds'][0]['event_ids']);
        $this->assertSame('Challenge Event Aachen', $data['entries'][0]['title']);
    }

    /** Unfolded, with plain line breaks. */
    private function ics(string $path = ''): string
    {
        $body = $this->get('/api/calendar'.$path.'.ics')->assertOk()->getContent();

        return str_replace(["\r\n ", "\r\n"], ['', "\n"], $body);
    }

    private function freshIcs(): string
    {
        Cache::flush();

        return $this->ics();
    }

    /** @return array<int, int> as shown in the calendar */
    private function sequences(): array
    {
        preg_match_all('/UID:event-(\d+)@.*?SEQUENCE:(\d+)/s', $this->freshIcs(), $found);

        return array_combine(array_map(intval(...), $found[1]), array_map(intval(...), $found[2]));
    }

    /** @param list<int> $programs */
    private function addEvent(int $id, string $name, string $date, array $programs, string $country): void
    {
        DB::table('event')->insert([
            'id' => $id, 'name' => $name, 'slug' => strtolower($name), 'level' => 1, 'season' => 1, 'regional_partner' => 1,
            'date' => $date, 'days' => 1, 'country' => $country, 'link' => 'https://old.example.org/'.strtolower($name),
        ]);
        foreach ($programs as $program) {
            DB::table('event_program')->insert(['event' => $id, 'first_program' => $program]);
        }
        DB::table('event_public_info')->insert(['event' => $id, 'ics_sequence' => 5, 'data' => json_encode([
            'address' => 'Halle Süd, 52062 Aachen',
            'contact' => [['contact' => 'Ada', 'contact_infos' => 'ada@example.org']],
            'programs' => [['first_program' => $programs[0], 'capacity' => 8, 'teams' => [
                ['ref' => '12', 'name' => 'Müllers Bäcker', 'organization' => 'Schule', 'location' => 'Köln'],
            ], 'scheduledata' => ['quali_spots' => 0, 'qualifies_to' => null]]],
        ])]);
    }

    private function addTimes(int $event): void
    {
        DB::table('plan')->insert(['id' => 9, 'event' => $event, 'last_change' => '2026-12-01 10:00:00']);
        DB::table('activity_group')->insert(['id' => 9, 'plan' => 9]);
        DB::table('m_activity_type_detail')->insert(['id' => 9, 'code' => 'c_opening', 'name' => 'Eröffnung', 'first_program' => 3]);
        DB::table('activity')->insert([
            'id' => 9, 'activity_group' => 9, 'activity_type_detail' => 9, 'public_time' => 1,
            'start' => '2027-01-30 09:00:00', 'end' => '2027-01-30 09:30:00',
        ]);
    }

    private function createSchema(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->string('official_name')->nullable();
            $table->string('color_hex')->nullable();
            $table->string('ics_postfix')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
        });
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'ics_postfix' => 'explore', 'sequence' => 1],
            ['id' => 3, 'name' => 'CHALLENGE', 'display_name' => 'Challenge', 'ics_postfix' => 'challenge', 'sequence' => 2],
        ]);
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('slug')->nullable();
            $table->unsignedInteger('regional_partner')->nullable();
            $table->unsignedInteger('level')->default(1);
            $table->unsignedInteger('season')->default(1);
            $table->date('date');
            $table->unsignedTinyInteger('days')->default(1);
            $table->string('link')->nullable();
            $table->string('country', 2)->nullable();
            $table->unsignedTinyInteger('publication_preview_level')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('draht_id')->nullable();
        });
        Schema::create('publication', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('level');
            $table->timestamp('last_change');
        });
        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->timestamp('last_change')->nullable();
        });
        Schema::create('activity_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('explore_group')->nullable();
        });
        Schema::create('m_activity_type_detail', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('extra_block', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('type')->nullable();
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('activity', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('activity_group');
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('extra_block')->nullable();
            $table->unsignedInteger('explore_group')->nullable();
            $table->boolean('public_time')->default(false);
            $table->dateTime('start');
            $table->dateTime('end');
        });
        (require database_path('migrations/2027_01_01_100000_create_event_public_info_table.php'))->up();
        (require database_path('migrations/2027_01_01_110000_create_calendar_usage_tables.php'))->up();
    }
}
