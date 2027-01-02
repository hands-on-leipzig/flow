<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\Event;
use App\Services\NoticeService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ActsAsEventUser;
use Tests\TestCase;

class NoticeApiTest extends TestCase
{
    use ActsAsEventUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Notice API tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->actingAsEventUser([1]);
        DB::statement('PRAGMA foreign_keys = ON');
        $this->createSchema();
        $this->seedCatalog();
        $this->mockDraht([]);
        Carbon::setTestNow(Carbon::parse('2026-11-15', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_red_dot_messages_come_before_time_and_sort_within_kind(): void
    {
        $this->seedEvent(date: '2026-11-20', withPlan: false);

        $keys = $this->messageKeys();

        $this->assertSame(
            ['rooms_activities', 'rooms_teams', 'time_registration_closed', 'time_publish_four_weeks'],
            $keys
        );
    }

    public function test_teams_instances_interpolate_program_and_jump_to_that_program(): void
    {
        $this->seedEvent(date: '2026-11-20', programs: [
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore'],
            ['id' => 2, 'name' => 'CHALLENGE', 'display_name' => 'Challenge'],
        ]);
        DB::table('team')->insert([
            ['id' => 1, 'name' => 'Local Explore', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 10],
            ['id' => 2, 'name' => 'Same', 'event' => 1, 'first_program' => 2, 'team_number_hot' => 20],
        ]);
        $this->mockDraht([
            [
                'first_program' => 1,
                'name' => 'EXPLORE',
                'teams' => [['ref' => '10', 'name' => 'Draht Explore']],
            ],
            [
                'first_program' => 2,
                'name' => 'CHALLENGE',
                'teams' => [['ref' => '20', 'name' => 'Same']],
            ],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $teams = collect($payload['messages'])->where('key', 'teams_discrepancy')->values();

        $this->assertCount(1, $teams);
        $this->assertSame('Die aktuellen Anmeldungen für Explore weichen von den Teams in FLOW ab. Bitte auf der Teams-Seite abgleichen.', $teams[0]['body']);
        $this->assertSame('/plan/teams/explore', $teams[0]['jump_path']);
        $this->assertSame('explore', $teams[0]['program']);
        $this->assertFalse($payload['dots']['teams_by_program']['challenge']);
        $this->assertTrue($payload['dots']['teams_by_program']['explore']);
    }

    public function test_teams_notice_on_teamdaten_screen_jumps_to_teamdaten(): void
    {
        DB::table('m_help_screen')->insert(
            ['id' => 2, 'key' => 'teams-data', 'name' => 'Teamdaten', 'route_path' => '/plan/teams/data', 'sort_order' => 2],
        );
        DB::table('m_notice')->where('key', 'teams_discrepancy')->update(['help_screen' => 2]);
        $this->seedEvent(date: '2026-11-20', programs: [
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore'],
        ]);
        $this->mockDraht([
            [
                'first_program' => 1,
                'name' => 'EXPLORE',
                'teams' => [['ref' => '10', 'name' => 'Draht Explore']],
            ],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $teams = collect($payload['messages'])->where('key', 'teams_discrepancy')->values();

        $this->assertCount(1, $teams);
        $this->assertSame('teams-data', $teams[0]['screen_key']);
        $this->assertSame('/plan/teams/data', $teams[0]['jump_path']);
        $this->assertSame('explore', $teams[0]['program']);
    }

    public function test_no_plan_turns_schedule_off_and_rooms_on(): void
    {
        $this->seedEvent(date: '2026-11-20', withPlan: false);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $keys = collect($payload['messages'])->pluck('key')->all();

        $this->assertFalse($payload['dots']['schedule']);
        $this->assertNotContains('schedule_counts', $keys);
        $this->assertTrue($payload['dots']['rooms']);
        $this->assertTrue($payload['dots']['rooms_activities']);
        $this->assertTrue($payload['dots']['rooms_teams']);
        $this->assertContains('rooms_activities', $keys);
        $this->assertContains('rooms_teams', $keys);
        $this->assertFalse($payload['dots']['volunteers_staffing']);
    }

    public function test_count_mismatch_lights_schedule_once(): void
    {
        $this->seedEvent(date: '2026-11-20');
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'e_teams'],
            ['id' => 2, 'name' => 'c_teams'],
            ['id' => 3, 'name' => 'f8_teams'],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 1, 'set_value' => '5'],
            ['plan' => 1, 'parameter' => 2, 'set_value' => '0'],
            ['plan' => 1, 'parameter' => 3, 'set_value' => '0'],
        ]);
        $this->mockDraht([
            [
                'first_program' => 1,
                'name' => 'EXPLORE',
                'teams' => [
                    ['ref' => '1', 'name' => 'A'],
                    ['ref' => '2', 'name' => 'B'],
                ],
            ],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $schedule = collect($payload['messages'])->where('key', 'schedule_counts');

        $this->assertTrue($payload['dots']['schedule']);
        $this->assertCount(1, $schedule);
        $this->assertSame('Teamzahlen oder Kapazitäten prüfen.', $schedule->first()['body']);
    }

    public function test_count_mismatch_on_teams_screen_is_one_notice_per_program(): void
    {
        DB::table('m_notice')->where('key', 'schedule_counts')->update(['help_screen' => 3]);
        $this->seedEvent(date: '2026-11-20', programs: [
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore'],
            ['id' => 2, 'name' => 'CHALLENGE', 'display_name' => 'Challenge'],
        ]);
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'e_teams'],
            ['id' => 2, 'name' => 'c_teams'],
            ['id' => 3, 'name' => 'f8_teams'],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 1, 'set_value' => '5'],
            ['plan' => 1, 'parameter' => 2, 'set_value' => '1'],
            ['plan' => 1, 'parameter' => 3, 'set_value' => '0'],
        ]);
        $this->mockDraht([
            [
                'first_program' => 1,
                'name' => 'EXPLORE',
                'teams' => [['ref' => '1', 'name' => 'A']],
            ],
            [
                'first_program' => 2,
                'name' => 'CHALLENGE',
                'teams' => [['ref' => '9', 'name' => 'C']],
            ],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $schedule = collect($payload['messages'])->where('key', 'schedule_counts')->values();

        $this->assertCount(1, $schedule);
        $this->assertSame('explore', $schedule[0]['program']);
        $this->assertSame('/plan/teams/explore', $schedule[0]['jump_path']);
        $this->assertTrue($payload['dots']['schedule']);
        $this->assertTrue($payload['dots']['schedule_counts_by_program']['explore']);
        $this->assertFalse($payload['dots']['schedule_counts_by_program']['challenge']);
    }

    public function test_qualification_and_finale_compare_the_plan_with_the_capacity_except_for_explore(): void
    {
        $this->seedEvent(date: '2026-11-20', programs: [
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore'],
            ['id' => 2, 'name' => 'CHALLENGE', 'display_name' => 'Challenge'],
            ['id' => 3, 'name' => 'FUTURE_8', 'display_name' => 'Future 8+'],
        ]);
        foreach (['e_teams' => 1, 'c_teams' => 16, 'f8_teams' => 16] as $name => $planned) {
            $id = DB::table('m_parameter')->insertGetId(['name' => $name]);
            DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => $id, 'set_value' => (string) $planned]);
        }
        $this->mockDraht([
            ['first_program' => 1, 'name' => 'EXPLORE', 'capacity' => 6, 'teams' => [['ref' => '1', 'name' => 'A']]],
            ['first_program' => 2, 'name' => 'CHALLENGE', 'capacity' => 16, 'teams' => []],
            ['first_program' => 3, 'name' => 'FUTURE_8', 'capacity' => 15, 'teams' => []],
        ]);
        $dots = function (int $level): array {
            DB::table('event')->where('id', 1)->update(['level' => $level]);

            return $this->getJson('/api/events/1/notices')->assertOk()->json('dots.schedule_counts_by_program');
        };

        foreach ([2, 3] as $level) {
            $counts = $dots($level);
            $this->assertFalse($counts['explore'], 'Explore follows the registered teams');
            $this->assertFalse($counts['challenge'], 'Challenge matches the capacity');
            $this->assertTrue(collect($counts)->except(['explore', 'challenge'])->first(), 'Future differs from the capacity');
        }

        $this->assertTrue($dots(1)['challenge'], 'A regional follows the registered teams');
    }

    public function test_missing_teams_light_teamdaten_in_a_qualification_but_not_in_a_regional(): void
    {
        $this->addNotice('registration_counts', 'red_dot', 'registration_counts', 2, 'Für {program} sind im Ablauf {planned} Teams geplant, angemeldet sind {registered}.', 9);
        $this->seedEvent(date: '2026-11-20', programs: [['id' => 2, 'name' => 'CHALLENGE', 'display_name' => 'Challenge']]);
        DB::table('m_parameter')->insert(['id' => 2, 'name' => 'c_teams', 'value' => '11']);
        DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => 2, 'set_value' => '15']);
        $this->mockDraht(
            [['first_program' => 2, 'name' => 'CHALLENGE', 'capacity' => 15, 'scheduledata' => ['id' => 102], 'teams' => []]],
            [102 => ['team_data_deadline' => '2026-11-14']],
        );
        $load = function (int $level): array {
            DB::table('event')->where('id', 1)->update(['level' => $level]);

            return $this->getJson('/api/events/1/notices')->assertOk()->json();
        };
        $cockpit = fn () => $this->getJson('/api/admin/cockpit/events/1/team-dot')->assertOk()->json('team');

        foreach ([2, 3] as $level) {
            $payload = $load($level);
            $this->assertFalse($payload['dots']['schedule']);
            $this->assertTrue($payload['dots']['registration_counts']);
            $this->assertSame(
                'Für Challenge sind im Ablauf 15 Teams geplant, angemeldet sind 0.',
                collect($payload['messages'])->firstWhere('key', 'registration_counts')['body'],
            );
            $this->assertTrue($cockpit());
        }

        $payload = $load(1);
        $this->assertTrue($payload['dots']['schedule']);
        $this->assertFalse($payload['dots']['registration_counts']);
        $this->assertNotContains('registration_counts', collect($payload['messages'])->pluck('key')->all());
        $this->assertFalse($cockpit());
    }

    public function test_team_count_without_a_stored_value_uses_the_default_like_the_schedule_page(): void
    {
        $this->seedEvent(date: '2026-11-20');
        DB::table('event')->where('id', 1)->update(['level' => 3]);
        DB::table('m_parameter')->insert(['id' => 1, 'name' => 'e_teams', 'value' => '7']);
        $this->mockDraht([['first_program' => 1, 'name' => 'EXPLORE', 'capacity' => 0, 'teams' => []]]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();

        $this->assertTrue($payload['dots']['schedule']);
        $this->assertTrue($payload['dots']['schedule_counts_by_program']['explore']);
        $this->assertContains('schedule_counts', collect($payload['messages'])->pluck('key')->all());
    }

    public function test_unattached_program_does_not_affect_schedule_counts(): void
    {
        $this->seedEvent(date: '2026-11-20');
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'e_teams'],
            ['id' => 2, 'name' => 'c_teams'],
            ['id' => 3, 'name' => 'f8_teams'],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 1, 'set_value' => '1'],
            ['plan' => 1, 'parameter' => 2, 'set_value' => '99'],
            ['plan' => 1, 'parameter' => 3, 'set_value' => '0'],
        ]);
        $this->mockDraht([
            [
                'first_program' => 1,
                'name' => 'EXPLORE',
                'teams' => [['ref' => '1', 'name' => 'A']],
            ],
            [
                'first_program' => 2,
                'name' => 'CHALLENGE',
                'teams' => [['ref' => '9', 'name' => 'C']],
            ],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();

        $this->assertFalse($payload['dots']['schedule']);
        $this->assertNotContains('schedule_counts', collect($payload['messages'])->pluck('key')->all());
    }

    public function test_time_outside_window_is_omitted_and_restore_does_not_resurrect_it(): void
    {
        $this->seedEvent(date: '2026-11-20');
        Carbon::setTestNow(Carbon::parse('2026-10-15', config('app.timezone')));

        $noticeId = (int) DB::table('m_notice')->where('key', 'time_registration_closed')->value('id');
        $this->postJson("/api/events/1/notices/{$noticeId}/hide")->assertNoContent();
        $this->postJson('/api/events/1/notices/restore')->assertNoContent();

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertNotContains('time_registration_closed', collect($payload['messages'])->pluck('key')->all());
        $this->assertFalse($payload['restore_available']);
    }

    public function test_hide_forbidden_on_red_dot_and_hides_in_window_time_row(): void
    {
        $this->seedEvent(date: '2026-11-20');

        $redId = (int) DB::table('m_notice')->where('key', 'rooms_activities')->value('id');
        $this->postJson("/api/events/1/notices/{$redId}/hide")->assertForbidden();

        $timeId = (int) DB::table('m_notice')->where('key', 'time_registration_closed')->value('id');
        $before = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertContains('time_registration_closed', collect($before['messages'])->pluck('key')->all());
        $this->assertFalse($before['restore_available']);

        $this->postJson("/api/events/1/notices/{$timeId}/hide")->assertNoContent();

        $hidden = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertNotContains('time_registration_closed', collect($hidden['messages'])->pluck('key')->all());
        $this->assertTrue($hidden['restore_available']);

        $this->postJson('/api/events/1/notices/restore')->assertNoContent();
        $restored = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertContains('time_registration_closed', collect($restored['messages'])->pluck('key')->all());
        $this->assertFalse($restored['restore_available']);
    }

    public function test_assigning_team_without_team_plan_clears_rooms_teams_dot(): void
    {
        $this->seedEvent(date: '2026-11-20');
        DB::table('team')->insert([
            'id' => 1,
            'name' => 'Alpha',
            'event' => 1,
            'first_program' => 1,
            'team_number_hot' => 10,
        ]);
        DB::table('room')->insert([
            'id' => 1,
            'event' => 1,
            'name' => 'Aula',
        ]);

        $before = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertTrue($before['dots']['rooms_teams']);
        $this->assertDatabaseMissing('team_plan', ['team' => 1, 'plan' => 1]);

        $this->putJson('/api/rooms/assign-teams', [
            'team_id' => 1,
            'room_id' => 1,
            'event' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('team_plan', [
            'team' => 1,
            'plan' => 1,
            'room' => 1,
        ]);

        $after = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($after['dots']['rooms_teams']);
        $this->assertNotContains('rooms_teams', collect($after['messages'])->pluck('key')->all());
    }

    public function test_relative_window_is_inclusive_on_start_and_event_day(): void
    {
        $this->seedEvent(date: '2026-09-20');
        $threeDays = 'Weniger als drei Tage bis zur Veranstaltung. Die Informationen zum Zeitplan auf der öffentlichen Seite sollten jetzt „Volle Details“ sein.';

        Carbon::setTestNow(Carbon::parse('2026-09-18', config('app.timezone')));
        $this->assertContains($threeDays, $this->messageBodies());

        Carbon::setTestNow(Carbon::parse('2026-09-20', config('app.timezone')));
        $this->assertContains($threeDays, $this->messageBodies());

        Carbon::setTestNow(Carbon::parse('2026-09-17', config('app.timezone')));
        $this->assertNotContains($threeDays, $this->messageBodies());

        Carbon::setTestNow(Carbon::parse('2026-09-21', config('app.timezone')));
        $this->assertNotContains($threeDays, $this->messageBodies());
    }

    public function test_event_day_shows_cockpit_dot_and_notice_only_on_that_day(): void
    {
        $this->seedEvent(date: '2026-09-20');

        Carbon::setTestNow(Carbon::parse('2026-09-19', config('app.timezone')));
        $before = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($before['dots']['event_day']);
        $this->assertNotContains('event_day_cockpit', collect($before['messages'])->pluck('key')->all());

        Carbon::setTestNow(Carbon::parse('2026-09-20', config('app.timezone')));
        $onDay = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertTrue($onDay['dots']['event_day']);
        $message = collect($onDay['messages'])->firstWhere('key', 'event_day_cockpit');
        $this->assertNotNull($message);
        $this->assertSame('live-cockpit-desktop', $message['screen_key']);
        $this->assertFalse($message['hideable']);

        Carbon::setTestNow(Carbon::parse('2026-09-21', config('app.timezone')));
        $after = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($after['dots']['event_day']);
    }

    public function test_payload_as_of_date_follows_override_not_now(): void
    {
        $this->seedEvent(date: '2026-09-20');
        Carbon::setTestNow(Carbon::parse('2026-10-15', config('app.timezone')));

        $event = Event::query()->findOrFail(1);
        $service = app(NoticeService::class);

        $nowKeys = collect($service->payload($event)['messages'])->pluck('key')->all();
        $this->assertNotContains('time_publish_three_days', $nowKeys);

        $asOf = Carbon::parse('2026-09-18', config('app.timezone'))->startOfDay();
        $overridden = $service->payload($event, $asOf);
        $this->assertContains('time_publish_three_days', collect($overridden['messages'])->pluck('key')->all());
        $this->assertContains('time_publish_four_weeks', collect($overridden['messages'])->pluck('key')->all());
    }

    public function test_today_query_without_admin_is_ignored(): void
    {
        $this->seedEvent(date: '2026-09-20');
        Carbon::setTestNow(Carbon::parse('2026-10-15', config('app.timezone')));

        $payload = $this->getJson('/api/events/1/notices?today=2026-09-18')->assertOk()->json();
        $this->assertNotContains('time_publish_three_days', collect($payload['messages'])->pluck('key')->all());
    }

    public function test_reihenfolge_counts_notice_names_planned_and_registered(): void
    {
        $this->addNotice('schedule_counts_reihenfolge', 'red_dot', 'schedule_counts', 3, 'Der Ablauf für {program} ist für {planned} Teams geplant, angemeldet sind {registered}.', 7);
        $this->seedEvent(date: '2026-11-20');
        DB::table('m_parameter')->insert(['id' => 1, 'name' => 'e_teams']);
        DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => 1, 'set_value' => '3']);
        $this->mockDraht([
            ['first_program' => 1, 'name' => 'EXPLORE', 'teams' => [['ref' => '10', 'name' => 'A'], ['ref' => '11', 'name' => 'B']]],
        ]);

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $row = collect($payload['messages'])->firstWhere('key', 'schedule_counts_reihenfolge');

        $this->assertSame('Der Ablauf für Explore ist für 3 Teams geplant, angemeldet sind 2.', $row['body']);
        $this->assertSame('explore', $row['program']);
        $this->assertSame('/plan/teams/explore', $row['jump_path']);
        $this->assertTrue($payload['dots']['schedule_counts_by_program']['explore']);
    }

    public function test_coach_with_overlapping_teams_gets_no_red_dot(): void
    {
        $this->addNotice('coach_conflicts', 'red_dot', 'coach_conflicts', 3, 'Bei {program} hat mindestens ein Coach zwei Teams zur gleichen Zeit.', 8);
        $this->seedEvent(date: '2026-11-20');
        $this->seedSlotActivities([
            1 => ['2026-11-20 10:00:00', '2026-11-20 10:30:00'],
            2 => ['2026-11-20 10:15:00', '2026-11-20 10:45:00'],
            3 => ['2026-11-20 12:00:00', '2026-11-20 12:30:00'],
        ]);
        DB::table('team')->insert([
            ['id' => 1, 'name' => 'A', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 10],
            ['id' => 2, 'name' => 'B', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 11],
        ]);
        DB::table('team_plan')->insert([
            ['team' => 1, 'plan' => 1, 'team_number_plan' => 1],
            ['team' => 2, 'plan' => 1, 'team_number_plan' => 2],
        ]);
        $coach = ['firstname' => 'Kim', 'name' => 'Coach', 'email' => 'kim@example.org'];
        $this->mockDraht([], [101 => [
            '10' => ['name' => 'A', 'coaches' => [$coach]],
            '11' => ['name' => 'B', 'coaches' => [$coach]],
        ]]);

        // Slots 1 and 2 overlap; the Reihenfolge page still marks the coach, but no dot or notice.
        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertArrayNotHasKey('coach_conflicts_by_program', $payload['dots']);
        $this->assertNotContains('coach_conflicts', collect($payload['messages'])->pluck('key')->all());
    }

    public function test_pending_hero_inquiry_lights_volunteers_until_decided(): void
    {
        DB::table('m_help_screen')->insert(
            ['id' => 8, 'key' => 'volunteers-people', 'name' => 'Personen', 'route_path' => '/plan/volunteers', 'sort_order' => 5],
        );
        $this->addNotice('volunteer_inquiries', 'red_dot', 'volunteer_inquiries_pending', 8, 'Es gibt offene Anfragen für eine Rolle.', 9);
        $this->seedEvent(date: '2026-11-20');

        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($payload['dots']['volunteer_inquiries']);

        DB::table('volunteer_inquiry')->insert([
            ['id' => 1, 'event' => 1, 'role' => 'Schiedsrichter', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org', 'status' => 'pending'],
            ['id' => 2, 'event' => 1, 'role' => 'Jury', 'first_name' => 'Kim', 'last_name' => 'Coach', 'email' => 'kim@example.org', 'status' => 'declined'],
        ]);
        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertTrue($payload['dots']['volunteer_inquiries']);
        // The reason stands on the page that carries the dot.
        $message = collect($payload['messages'])->firstWhere('key', 'volunteer_inquiries');
        $this->assertSame('volunteers-people', $message['screen_key']);
        $this->assertSame('/plan/volunteers', $message['jump_path']);

        DB::table('volunteer_inquiry')->where('id', 1)->update(['status' => 'accepted']);
        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($payload['dots']['volunteer_inquiries']);
        $this->assertNotContains('volunteer_inquiries', collect($payload['messages'])->pluck('key')->all());
    }

    public function test_incomplete_teams_light_teamdaten_only_after_deadline(): void
    {
        $this->addTeamDataScreen();
        $this->addNotice('team_data_incomplete', 'red_dot', 'team_data_incomplete', 2, 'Bei {teams} fehlt noch „Teamdaten vollständig“.', 9);
        $this->seedEvent(date: '2026-11-20');
        DB::table('team')->insert([
            ['id' => 1, 'name' => 'A', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 10],
            ['id' => 2, 'name' => 'B', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 11],
            ['id' => 3, 'name' => 'C', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 12],
        ]);
        DB::table('team_plan')->insert(['team' => 3, 'plan' => 1, 'team_number_plan' => 3, 'noshow' => true]);
        $people = fn (string $deadline) => [101 => [
            'team_data_deadline' => $deadline,
            '10' => ['name' => 'A', 'players_complete' => true],
            '11' => ['name' => 'B', 'players_complete' => false],
            '12' => ['name' => 'C', 'players_complete' => false],
        ]];

        // Deadline is today: not passed yet.
        $this->mockDraht([], $people('2026-11-15'));
        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $this->assertFalse($payload['dots']['team_data']);
        $this->assertNotContains('team_data_incomplete', collect($payload['messages'])->pluck('key')->all());

        // Passed: team B counts, no-show team C does not.
        $this->mockDraht([], $people('2026-11-14'));
        $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
        $row = collect($payload['messages'])->firstWhere('key', 'team_data_incomplete');
        $this->assertTrue($payload['dots']['team_data']);
        $this->assertSame('Bei 1 Team fehlt noch „Teamdaten vollständig“.', $row['body']);
        $this->assertSame('teams-data', $row['screen_key']);
    }

    public function test_missing_deadline_hint_shows_in_window_until_a_deadline_is_set(): void
    {
        $this->addTeamDataScreen();
        $this->addNotice('team_data_no_deadline', 'time', 'team_data_no_deadline', 2, 'Noch keine Frist gesetzt.', 18, -42, -7);
        $this->seedEvent(date: '2026-12-01');

        $this->mockDraht([], [101 => ['10' => ['name' => 'A']]]);
        $this->assertContains('team_data_no_deadline', $this->messageKeys());

        $this->mockDraht([], [101 => ['team_data_deadline' => '2026-11-25']]);
        $this->assertNotContains('team_data_no_deadline', $this->messageKeys());

        // Without an answer from DRAHT nothing is claimed.
        $this->mockDraht([]);
        $this->assertNotContains('team_data_no_deadline', $this->messageKeys());
    }

    public function test_missing_order_answers_light_bestellungen_for_coaches_and_helpers(): void
    {
        $this->seedOrders();
        $orders = function (): array {
            $payload = $this->getJson('/api/events/1/notices')->assertOk()->json();
            $keys = collect($payload['messages'])->whereIn('key', ['orders_missing_teams', 'orders_missing_helpers'])->pluck('key')->values()->all();

            return [$payload['dots']['orders_teams'], $payload['dots']['orders_helpers'], $keys];
        };

        $this->assertSame([true, true, ['orders_missing_teams', 'orders_missing_helpers']], $orders());

        // Two people in the team, two meals: only the helper is left.
        DB::table('event_team_meal_count')->insert(['team' => 1, 'meal_value' => 'vegan', 'count' => 2]);
        $this->assertSame([false, true, ['orders_missing_helpers']], $orders());

        // The meal alone is not enough while T-shirts are asked for, too.
        DB::table('event_volunteer_roster_detail')->insert(['event_volunteer_roster' => 1, 'meal' => 'vegan']);
        $this->assertSame([false, true, ['orders_missing_helpers']], $orders());

        DB::table('event')->update(['volunteer_collect_t_shirt' => false]);
        $this->assertSame([false, false, []], $orders());
    }

    public function test_switched_off_questions_and_cancelled_helpers_never_light_bestellungen(): void
    {
        $this->seedOrders();
        $dots = function (): array {
            $dots = $this->getJson('/api/events/1/notices')->assertOk()->json('dots');

            return [$dots['orders_teams'], $dots['orders_helpers']];
        };

        // Teams are only asked for meals; helpers still owe the T-shirt.
        DB::table('event')->update(['collect_meal' => false]);
        $this->assertSame([false, true], $dots());

        DB::table('event')->update(['volunteer_collect_t_shirt' => false]);
        $this->assertSame([false, false], $dots());

        DB::table('event')->update(['collect_meal' => true]);
        DB::table('event_volunteer_roster')->update(['cancelled_at' => '2026-11-10']);
        $this->assertSame([true, false], $dots());

        // Without an answer from DRAHT nothing is claimed about the teams.
        $this->mockDraht([]);
        $this->assertSame([false, false], $dots());
    }

    private function seedOrders(): void
    {
        // The notices belong to the pages where the answers are collected: Teamdaten and Helfer:innenliste.
        DB::table('m_help_screen')->insert([
            ['id' => 2, 'key' => 'teams-data', 'name' => 'Teamdaten', 'route_path' => '/plan/teams/data', 'sort_order' => 2],
            ['id' => 6, 'key' => 'volunteers-roster', 'name' => 'Helfer:innenliste', 'route_path' => '/plan/volunteers/roster', 'sort_order' => 6],
        ]);
        $this->addNotice('orders_missing_teams', 'red_dot', 'orders_missing_teams', 2, 'Es fehlen Rückmeldungen von Coaches.', 8);
        $this->addNotice('orders_missing_helpers', 'red_dot', 'orders_missing_helpers', 6, 'Es fehlen Rückmeldungen von Helfer:innen.', 9);
        $this->seedEvent(date: '2026-11-20');
        DB::table('team')->insert(['id' => 1, 'name' => 'A', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 10]);
        $this->mockDraht([], [101 => ['10' => [
            'name' => 'A',
            'coaches' => [['firstname' => 'C', 'name' => 'C']],
            'players' => [['firstname' => 'K', 'name' => 'K']],
        ]]]);
        DB::table('event_volunteer_meal_option')->insert(['event' => 1, 'value' => 'vegan', 'label' => 'Vegan']);
        DB::table('volunteer_person')->insert(['id' => 1, 'first_name' => 'H', 'last_name' => 'H']);
        DB::table('event_volunteer_roster')->insert(['id' => 1, 'event' => 1, 'volunteer_person' => 1]);
    }

    private function addTeamDataScreen(): void
    {
        DB::table('m_help_screen')->insert(
            ['id' => 2, 'key' => 'teams-data', 'name' => 'Teamdaten', 'route_path' => '/plan/teams/data', 'sort_order' => 2],
        );
    }

    private function addNotice(string $key, string $kind, string $condition, int $screen, string $body, int $sort, ?int $relStart = null, ?int $relEnd = null): void
    {
        DB::table('m_notice')->insert([
            'key' => $key,
            'kind' => $kind,
            'condition_key' => $condition,
            'help_screen' => $screen,
            'title' => null,
            'body' => $body,
            'sort_order' => $sort,
            'time_mode' => $relStart === null ? null : 'relative',
            'rel_start_days' => $relStart,
            'rel_end_days' => $relEnd,
        ]);
    }

    /**
     * One Explore jury activity per plan slot.
     *
     * @param  array<int, array{0: string, 1: string}>  $bySlot
     */
    private function seedSlotActivities(array $bySlot): void
    {
        Schema::create('activity_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
        });
        Schema::create('m_activity_type_detail', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('extra_block', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
        });
        Schema::create('m_visibility', function (Blueprint $table) {
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('role');
        });
        Schema::create('activity', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('activity_group');
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('extra_block')->nullable();
            $table->dateTime('start');
            $table->dateTime('end');
            $table->unsignedInteger('jury_team')->nullable();
            $table->unsignedInteger('table_1_team')->nullable();
            $table->unsignedInteger('table_2_team')->nullable();
            $table->unsignedInteger('slot_team')->nullable();
        });

        DB::table('activity_group')->insert(['id' => 1, 'plan' => 1]);
        DB::table('m_activity_type_detail')->insert(['id' => 1, 'name' => 'Jury', 'code' => 'e_jury', 'first_program' => 1]);
        DB::table('m_visibility')->insert(['activity_type_detail' => 1, 'role' => 8]);
        foreach ($bySlot as $slot => [$start, $end]) {
            DB::table('activity')->insert([
                'activity_group' => 1,
                'activity_type_detail' => 1,
                'start' => $start,
                'end' => $end,
                'jury_team' => $slot,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function messageKeys(): array
    {
        return collect($this->getJson('/api/events/1/notices')->assertOk()->json('messages'))
            ->pluck('key')
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function messageBodies(): array
    {
        return collect($this->getJson('/api/events/1/notices')->assertOk()->json('messages'))
            ->pluck('body')
            ->values()
            ->all();
    }

    /**
     * @param  list<array{first_program: int, name: string, teams: list<array<string, string>>}>  $programs
     */
    public function test_cockpit_team_dot_has_the_same_reasons_as_the_menu(): void
    {
        $this->seedEvent(date: '2026-11-20');
        DB::table('team')->insert(['id' => 1, 'name' => 'A', 'event' => 1, 'first_program' => 1, 'team_number_hot' => 10]);
        $draht = fn (string $name) => [['first_program' => 1, 'name' => 'EXPLORE', 'scheduledata' => ['id' => 101], 'teams' => [['ref' => '10', 'name' => $name]]]];
        $people = fn (bool $complete) => [101 => ['team_data_deadline' => '2026-11-14', '10' => ['name' => 'A', 'players_complete' => $complete]]];
        $dot = fn () => $this->getJson('/api/admin/cockpit/events/1/team-dot')->assertOk()->json('team');

        $this->mockDraht($draht('A'), $people(true));
        $this->assertFalse($dot());

        $this->mockDraht($draht('Other name'), $people(true));
        $this->assertTrue($dot());

        $this->mockDraht($draht('A'), $people(false));
        $this->assertTrue($dot());

        // Without an answer from DRAHT the dot is unknown, not green.
        $this->mockDraht($draht('A'));
        $this->assertNull($dot());
        $this->mockDraht([['first_program' => 1, 'name' => 'EXPLORE', 'scheduledata' => null, 'teams' => []]], $people(true));
        $this->assertNull($dot());
    }

    public function test_cockpit_team_dot_lights_for_missing_order_answers(): void
    {
        $this->seedOrders();
        $teams = DB::table('team')->get()->map(fn ($team) => ['ref' => (string) $team->team_number_hot, 'name' => $team->name])->all();
        $this->mockDraht([['first_program' => 1, 'name' => 'EXPLORE', 'scheduledata' => ['id' => 101], 'teams' => $teams]], [101 => ['10' => [
            'name' => 'A', 'players_complete' => true, 'coaches' => [['name' => 'Coach']], 'players' => [['name' => 'Kid']],
        ]]]);
        $this->getJson('/api/admin/cockpit/events/1/team-dot')->assertOk()->assertJson(['team' => true]);

        DB::table('event_team_meal_count')->insert(['team' => 1, 'meal_value' => 'vegan', 'count' => 2]);
        $this->getJson('/api/admin/cockpit/events/1/team-dot')->assertOk()->assertJson(['team' => false]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $people  DRAHT event id => people payload
     */
    private function mockDraht(array $programs, array $people = []): void
    {
        $this->mock(DrahtController::class, function ($mock) use ($programs, $people) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'programs' => $programs,
            ]));
            $mock->shouldReceive('fetchScheduleData')->andReturn(['ok' => true, 'data' => ['programs' => $programs]]);
            $mock->shouldReceive('getPeople')->andReturnUsing(
                fn (int $drahtId) => isset($people[$drahtId])
                    ? response()->json($people[$drahtId])
                    : response()->json(['error' => 'not found'], 404)
            );
        });
    }

    /**
     * @param  list<array{id: int, name: string, display_name: string}>  $programs
     */
    private function seedEvent(string $date, bool $withPlan = true, array $programs = []): void
    {
        if ($programs === []) {
            $programs = [
                ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore'],
            ];
        }

        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Test Event',
            'date' => $date,
        ]);

        foreach ($programs as $i => $program) {
            DB::table('m_first_program')->insert([
                'id' => $program['id'],
                'name' => $program['name'],
                'display_name' => $program['display_name'],
                'sequence' => $i + 1,
            ]);
            DB::table('event_program')->insert([
                'event' => 1,
                'first_program' => $program['id'],
                'draht_id' => 100 + $program['id'],
            ]);
        }

        if ($withPlan) {
            DB::table('plan')->insert([
                'id' => 1,
                'name' => 'Plan',
                'event' => 1,
            ]);
        }
    }

    private function seedCatalog(): void
    {
        $screens = [
            ['id' => 1, 'key' => 'publish-distribution', 'name' => 'Öffentliche Seite', 'route_path' => '/plan/publish', 'sort_order' => 1],
            ['id' => 3, 'key' => 'teams-program', 'name' => 'Details pro Team', 'route_path' => '/plan/teams/:program', 'sort_order' => 3],
            ['id' => 7, 'key' => 'rooms', 'name' => 'Räume', 'route_path' => '/plan/rooms', 'sort_order' => 4],
            ['id' => 9, 'key' => 'volunteers-staffing', 'name' => 'Zuordnung', 'route_path' => '/plan/volunteers/staffing', 'sort_order' => 7],
            ['id' => 12, 'key' => 'schedule-general', 'name' => 'Ablauf - Allgemein', 'route_path' => '/plan/schedule', 'sort_order' => 10],
            ['id' => 28, 'key' => 'live-cockpit-desktop', 'name' => 'Cockpit', 'route_path' => '/plan/live/cockpit', 'sort_order' => 28],
        ];
        foreach ($screens as $screen) {
            DB::table('m_help_screen')->insert($screen);
        }

        $notices = [
            ['key' => 'teams_discrepancy', 'kind' => 'red_dot', 'condition_key' => 'teams_discrepancy', 'help_screen' => 3, 'body' => 'Die aktuellen Anmeldungen für {program} weichen von den Teams in FLOW ab. Bitte auf der Teams-Seite abgleichen.', 'sort_order' => 1, 'time_mode' => null],
            ['key' => 'schedule_counts', 'kind' => 'red_dot', 'condition_key' => 'schedule_counts', 'help_screen' => 12, 'body' => 'Teamzahlen oder Kapazitäten prüfen.', 'sort_order' => 2, 'time_mode' => null],
            ['key' => 'rooms_activities', 'kind' => 'red_dot', 'condition_key' => 'rooms_activities', 'help_screen' => 7, 'body' => 'Noch nicht alle Aktivitäten zugeordnet.', 'sort_order' => 3, 'time_mode' => null],
            ['key' => 'rooms_teams', 'kind' => 'red_dot', 'condition_key' => 'rooms_teams', 'help_screen' => 7, 'body' => 'Noch nicht alle Teams zugeordnet.', 'sort_order' => 4, 'time_mode' => null],
            ['key' => 'staffing_below_min', 'kind' => 'red_dot', 'condition_key' => 'staffing_below_min', 'help_screen' => 9, 'body' => 'Einige Rollen in {scope} sind noch unter der Mindestempfehlung.', 'sort_order' => 5, 'time_mode' => null],
            ['key' => 'staffing_surplus', 'kind' => 'red_dot', 'condition_key' => 'staffing_surplus', 'help_screen' => 9, 'body' => 'Überzählige Rollen sind noch besetzt.', 'sort_order' => 6, 'time_mode' => null],
            ['key' => 'event_day_cockpit', 'kind' => 'red_dot', 'condition_key' => 'event_day', 'help_screen' => 28, 'body' => 'Im Cockpit hast du heute die Veranstaltung immer im Blick.', 'sort_order' => 7, 'time_mode' => null],
            ['key' => 'time_registration_closed', 'kind' => 'time', 'condition_key' => null, 'help_screen' => 12, 'body' => 'Der Anmeldeschluss war am 31.10.26. Die Anzahl Teams pro Programm sind jetzt fest. Der Ablauf sollte nochmal angeschaut werden.', 'sort_order' => 10, 'time_mode' => 'absolute', 'abs_start' => '2026-11-01', 'abs_end' => '2026-11-30'],
            ['key' => 'time_publish_four_weeks', 'kind' => 'time', 'condition_key' => null, 'help_screen' => 1, 'body' => 'Weniger als vier Wochen bis zur Veranstaltung. Die Informationen zum Zeitplan auf der öffentlichen Seite sollten mindestens „Wichtige Zeiten“ sein.', 'sort_order' => 11, 'time_mode' => 'relative', 'rel_start_days' => -28, 'rel_end_days' => 0],
            ['key' => 'time_publish_three_days', 'kind' => 'time', 'condition_key' => null, 'help_screen' => 1, 'body' => 'Weniger als drei Tage bis zur Veranstaltung. Die Informationen zum Zeitplan auf der öffentlichen Seite sollten jetzt „Volle Details“ sein.', 'sort_order' => 12, 'time_mode' => 'relative', 'rel_start_days' => -2, 'rel_end_days' => 0],
        ];

        foreach ($notices as $row) {
            DB::table('m_notice')->insert([
                'key' => $row['key'],
                'kind' => $row['kind'],
                'condition_key' => $row['condition_key'],
                'help_screen' => $row['help_screen'],
                'title' => null,
                'body' => $row['body'],
                'sort_order' => $row['sort_order'],
                'time_mode' => $row['time_mode'],
                'abs_start' => $row['abs_start'] ?? null,
                'abs_end' => $row['abs_end'] ?? null,
                'rel_start_days' => $row['rel_start_days'] ?? null,
                'rel_end_days' => $row['rel_end_days'] ?? null,
            ]);
        }
    }

    private function createSchema(): void
    {
        Schema::create('m_help_screen', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('key', 64)->unique();
            $table->string('name', 255);
            $table->string('route_path', 255);
            $table->unsignedInteger('sort_order');
        });

        Schema::create('m_notice', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->string('key', 64)->unique();
            $table->string('kind', 16);
            $table->string('condition_key', 64)->nullable();
            $table->unsignedInteger('help_screen');
            $table->string('title', 255)->nullable();
            $table->text('body');
            $table->unsignedInteger('sort_order');
            $table->string('time_mode', 16)->nullable();
            $table->date('abs_start')->nullable();
            $table->date('abs_end')->nullable();
            $table->integer('rel_start_days')->nullable();
            $table->integer('rel_end_days')->nullable();
        });

        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedTinyInteger('level')->nullable();
            $table->date('date')->nullable();
            $table->boolean('collect_meal')->nullable();
            $table->boolean('volunteer_collect_t_shirt')->nullable();
        });

        Schema::create('event_volunteer_meal_option', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('value');
            $table->string('label');
            $table->unsignedInteger('sequence')->default(0);
        });

        Schema::create('event_team_meal_count', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team');
            $table->string('meal_value');
            $table->unsignedInteger('count');
        });

        Schema::create('volunteer_person', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('first_name');
            $table->string('last_name');
        });

        Schema::create('event_volunteer_roster', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('volunteer_person');
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::create('event_volunteer_roster_detail', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event_volunteer_roster');
            $table->string('t_shirt_cut')->nullable();
            $table->string('t_shirt_size')->nullable();
            $table->string('meal')->nullable();
        });

        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
        });

        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('draht_id')->nullable();
        });

        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->unsignedInteger('event');
        });

        Schema::create('team', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name', 100);
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->integer('team_number_hot');
        });

        Schema::create('team_plan', function (Blueprint $table) {
            $table->unsignedInteger('team');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team_number_plan');
            $table->unsignedInteger('room')->nullable();
            $table->boolean('noshow')->default(false);
        });

        Schema::create('room', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->string('name');
        });

        Schema::create('m_parameter', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('value')->nullable();
        });

        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });

        Schema::create('event_notice_hidden', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event');
            $table->unsignedInteger('notice');
            $table->unique(['event', 'notice']);
        });

        Schema::create('event_staffing_role', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event');
            $table->unsignedInteger('m_role')->nullable();
            $table->string('label', 150)->nullable();
            $table->string('group_label', 150)->nullable();
            $table->unsignedSmallInteger('min')->default(0);
            $table->unsignedSmallInteger('best')->default(0);
            $table->boolean('surplus')->default(false);
            $table->unsignedSmallInteger('sequence')->default(0);
        });

        Schema::create('event_staffing_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event_staffing_role');
            $table->boolean('surplus')->default(false);
        });

        Schema::create('event_staffing_assignment', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event_staffing_role')->nullable();
            $table->unsignedInteger('event_staffing_group')->nullable();
            $table->unsignedInteger('volunteer_person')->nullable();
        });

        Schema::create('volunteer_inquiry', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('role', 255);
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255);
            $table->string('status', 20)->default('pending');
        });
    }
}
