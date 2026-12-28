<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class EventCockpitAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Carbon::setTestNow('2027-01-20 12:00:00');
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->createSchema();
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'Eigenes', 'date' => '2027-01-30', 'days' => 2],
            ['id' => 2, 'name' => 'Fremdes', 'date' => '2027-01-30', 'days' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_own_event_is_open_and_foreign_event_is_not(): void
    {
        $this->actingAsUser(admin: false, events: [1]);

        $this->getJson('/api/events/1/cockpit/schedule')
            ->assertOk()
            ->assertJsonPath('has_plan', false)
            ->assertJsonPath('now', []);
        $this->getJson('/api/events/2/cockpit/schedule')->assertForbidden();
    }

    public function test_schedule_names_the_latest_published_level_of_this_event(): void
    {
        $this->actingAsUser(admin: false, events: [1]);
        $path = '/api/events/1/cockpit/schedule';

        $this->getJson($path)->assertOk()->assertJsonPath('public_level', 1);

        DB::table('publication')->insert([
            ['event' => 1, 'level' => 3, 'last_change' => '2027-01-02 10:00:00'],
            ['event' => 1, 'level' => 4, 'last_change' => '2027-01-01 10:00:00'],
            ['event' => 2, 'level' => 2, 'last_change' => '2027-01-03 10:00:00'],
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('public_level', 3);
    }

    public function test_pin_settings_and_reset_are_closed_for_foreign_events(): void
    {
        $this->actingAsUser(admin: false, events: [1]);

        $this->getJson('/api/events/2/cockpit/settings')->assertForbidden();
        $this->putJson('/api/events/2/cockpit/settings', ['enabled' => true])->assertForbidden();
        $this->postJson('/api/events/2/cockpit/reset', ['attendance' => true])->assertForbidden();
        $this->postJson('/api/events/1/cockpit/reset')->assertUnprocessable();
    }

    public function test_admin_can_open_every_event(): void
    {
        $this->actingAsUser(admin: true, events: []);

        $this->getJson('/api/events/1/cockpit/schedule')->assertOk();
        $this->getJson('/api/events/2/cockpit/schedule')->assertOk();
    }

    public function test_every_planner_can_set_the_clock_before_and_after_the_event(): void
    {
        $this->actingAsUser(admin: false, events: [1]);

        foreach (['2027-01-20 12:00:00', '2027-02-02 12:00:00'] as $now) {
            Carbon::setTestNow($now);
            $this->getJson('/api/events/1/cockpit/schedule?test_time=09:15&test_day=2')
                ->assertOk()
                ->assertJsonPath('clock.date', '2027-01-31')
                ->assertJsonPath('clock.time', '09:15:00')
                ->assertJsonPath('clock.day', 2)
                ->assertJsonPath('clock.test_allowed', true);
        }
        $this->getJson('/api/events/2/cockpit/schedule?test_time=09:15&test_day=1')->assertForbidden();
    }

    public function test_only_the_real_clock_counts_on_the_days_of_the_event(): void
    {
        Carbon::setTestNow('2027-01-30 09:30:00'); // 10:30 in Berlin

        foreach ([false, true] as $admin) {
            $this->actingAsUser(admin: $admin, events: [1]);
            $this->getJson('/api/events/1/cockpit/schedule?test_time=08:00&test_day=2')
                ->assertOk()
                ->assertJsonPath('clock.date', '2027-01-30')
                ->assertJsonPath('clock.time', '10:30:00')
                ->assertJsonPath('clock.test_allowed', false);
        }
        $this->seedPlan();
        $this->postJson('/api/events/1/cockpit/timeshift/shift', ['minutes' => 10, 'test_time' => '08:00', 'test_day' => 1])
            ->assertOk()
            ->assertJsonPath('shifted_count', 1);
        $this->assertSame('2027-01-30 10:00:00', DB::table('activity')->orderBy('id')->value('start'));
    }

    public function test_shift_moves_the_same_activities_the_test_clock_shows_as_next(): void
    {
        $this->seedPlan();
        $this->actingAsUser(admin: true, events: []);

        $this->getJson('/api/events/1/cockpit/timeshift/bootstrap?test_time=10:30&test_day=1')
            ->assertOk()
            ->assertJsonPath('now_time', '10:30')
            ->assertJsonPath('end_of_day_time', '12:00');
        $this->postJson('/api/events/1/cockpit/timeshift/shift', ['minutes' => 10, 'test_time' => '10:30', 'test_day' => 1])
            ->assertOk()
            ->assertJsonPath('shifted_count', 1)
            ->assertJsonPath('end_of_day_time', '12:10');

        $this->assertSame(
            ['2027-01-30 10:00:00', '2027-01-30 11:10:00', '2027-01-31 11:00:00'],
            DB::table('activity')->orderBy('id')->pluck('start')->all(),
        );
    }

    public function test_shift_checks_event_access_minutes_and_lock(): void
    {
        $this->seedPlan();
        $this->actingAsUser(admin: false, events: [2]);
        $this->getJson('/api/events/1/cockpit/timeshift/bootstrap')->assertForbidden();
        $this->postJson('/api/events/1/cockpit/timeshift/shift', ['minutes' => 10])->assertForbidden();

        $this->actingAsUser(admin: true, events: []);
        $body = ['test_time' => '08:00', 'test_day' => 1];
        foreach ([0, 7, 65, -5] as $minutes) {
            $this->postJson('/api/events/1/cockpit/timeshift/shift', $body + ['minutes' => $minutes])->assertStatus(422);
        }
        DB::table('plan')->update(['locked' => true]);
        $this->postJson('/api/events/1/cockpit/timeshift/shift', $body + ['minutes' => 10])->assertStatus(423);

        $this->assertSame('2027-01-30 10:00:00', DB::table('activity')->orderBy('id')->value('start'));
    }

    public function test_results_leave_out_the_last_future_round_and_keep_its_state(): void
    {
        $this->seedFutureRounds([0, 1, 2, 3]);
        DB::table('scor_event')->insert(['event' => 1, 'public_rounds' => '[1,3]']);
        $this->actingAsUser(admin: false, events: [1]);

        $this->getJson('/api/events/1/cockpit/results')
            ->assertOk()
            ->assertJsonPath('challenge', null)
            ->assertJsonPath('future.sequence', 2)
            ->assertJsonPath('future.only_last', false)
            ->assertJsonPath('future.rounds.*.round', [1, 2])
            ->assertJsonPath('future.rounds.*.visible', [true, false]);

        $this->putJson('/api/events/1/cockpit/game-round', ['round' => 2, 'visible' => true])
            ->assertOk()
            ->assertJsonPath('rounds.*.visible', [true, true]);
        $this->putJson('/api/events/1/cockpit/game-round', ['round' => 1, 'visible' => false])
            ->assertOk()
            ->assertJsonPath('rounds.*.visible', [false, true]);
        $this->assertSame([-1, 2, 3], json_decode(DB::table('scor_event')->value('public_rounds')));

        DB::table('scor_event')->update(['public_rounds' => '[]']);
        $this->putJson('/api/events/1/cockpit/game-round', ['round' => 3, 'visible' => true])->assertOk();
        $this->assertSame([], json_decode(DB::table('scor_event')->value('public_rounds')));
    }

    public function test_results_with_a_single_future_round_offer_nothing(): void
    {
        $this->seedFutureRounds([0, 1]);
        $this->actingAsUser(admin: false, events: [1]);

        $this->getJson('/api/events/1/cockpit/results')
            ->assertOk()
            ->assertJsonPath('future.rounds', [])
            ->assertJsonPath('future.only_last', true);
    }

    public function test_results_and_stage_are_closed_for_foreign_events(): void
    {
        $this->actingAsUser(admin: false, events: [2]);

        foreach (['results', 'rounds', 'stage-presentations/bootstrap'] as $path) {
            $this->getJson("/api/events/1/cockpit/$path")->assertForbidden();
        }
        foreach (['game-round', 'auto-release', 'rounds', 'stage-presentations/selection', 'stage-presentations/lock'] as $path) {
            $this->putJson("/api/events/1/cockpit/$path")->assertForbidden();
        }
    }

    /** @param list<int> $rounds */
    private function seedFutureRounds(array $rounds): void
    {
        $future = FirstProgram::FUTURE_8->value;
        DB::table('m_first_program')->insert(['id' => $future, 'name' => 'FUTURE_8', 'sequence' => 2]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => $future]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        foreach ($rounds as $round) {
            DB::table('match')->insert(['plan' => 1, 'first_program' => $future, 'round' => $round]);
        }
    }

    private function seedPlan(): void
    {
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('activity_group')->insert(['id' => 1, 'plan' => 1]);
        foreach ([['2027-01-30', '10', '11'], ['2027-01-30', '11', '12'], ['2027-01-31', '11', '12']] as [$day, $from, $to]) {
            DB::table('activity')->insert(['activity_group' => 1, 'start' => "$day $from:00:00", 'end' => "$day $to:00:00"]);
        }
    }

    /** @param list<int> $events */
    private function actingAsUser(bool $admin, array $events): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => in_array($id, $events, true));
        $this->actingAs($user);
    }

    private function createSchema(): void
    {
        foreach (['event', 'event_program', 'm_first_program', 'plan', 'activity_group', 'activity', 'match', 'scor_event', 'publication'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('days')->default(1);
        });
        Schema::create('publication', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedTinyInteger('level');
            $table->dateTime('last_change');
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('logo_stem')->nullable();
            $table->integer('sequence')->default(0);
        });
        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->boolean('locked')->default(false);
        });
        Schema::create('match', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('round');
        });
        Schema::create('scor_event', function (Blueprint $table) {
            $table->unsignedInteger('event')->primary();
            $table->json('public_rounds')->nullable();
        });
        Schema::create('activity_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
        });
        Schema::create('activity', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('activity_group');
            $table->dateTime('start');
            $table->dateTime('end');
        });
    }
}
