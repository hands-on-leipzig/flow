<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\Event;
use App\Models\User;
use App\Services\CockpitService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** The Cockpit app works with a PIN session instead of the FLOW login. */
class CockpitAppTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Carbon::setTestNow('2026-11-14 09:15:20'); // 10:15:20 in Berlin
        $this->createSchema();
        DB::table('m_season')->insert(['id' => 1, 'year' => 2026]);
        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Day Event',
            'slug' => 'day-event',
            'season' => 1,
            'date' => '2026-11-14',
            'days' => 1,
            'cockpit_enabled' => true,
            'cockpit_pin' => app(CockpitService::class)->encryptPin('654321'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_schedule_needs_a_session_and_an_open_cockpit(): void
    {
        $this->getJson('/api/cockpit/day-event/schedule')->assertUnauthorized();

        $this->signIn();
        DB::table('event')->update(['cockpit_enabled' => false]);
        $this->getJson('/api/cockpit/day-event/schedule')->assertStatus(423);
    }

    public function test_schedule_uses_the_real_clock_only(): void
    {
        $this->signIn();

        $this->getJson('/api/cockpit/day-event/schedule?test_time=15:00&test_day=1')
            ->assertOk()
            ->assertJsonPath('has_plan', false)
            ->assertJsonPath('clock.date', '2026-11-14')
            ->assertJsonPath('clock.time', '10:15:20')
            ->assertJsonPath('now', [])
            ->assertJsonPath('next', []);
    }

    public function test_the_app_shows_the_published_level(): void
    {
        $this->signIn();
        $this->getJson('/api/cockpit/day-event/schedule')->assertOk()->assertJsonPath('public_level', 1);

        DB::table('publication')->insert(['event' => 1, 'level' => 4, 'last_change' => '2026-11-14 08:00:00']);
        $this->getJson('/api/cockpit/day-event/schedule')->assertOk()->assertJsonPath('public_level', 4);
    }

    public function test_a_test_clock_from_flow_moves_the_schedule(): void
    {
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        Carbon::setTestNow('2026-11-13 12:00:00'); // the day before
        $this->signIn();
        $this->actingAsUser(admin: false);
        $this->postJson('/api/events/1/cockpit/app-test-clock', ['time' => '25:00', 'day' => 1])->assertStatus(422);
        $clock = (string) $this->postJson('/api/events/1/cockpit/app-test-clock', ['time' => '15:00', 'day' => 1])
            ->assertOk()
            ->json('token');

        $this->getJson('/api/cockpit/day-event/schedule?test_clock='.urlencode($clock))
            ->assertOk()
            ->assertJsonPath('clock.date', '2026-11-14')
            ->assertJsonPath('clock.time', '15:00:00');
        $this->getJson('/api/cockpit/day-event/schedule?test_clock=erfunden')->assertStatus(422);

        // The clock is no login, and a session is no clock.
        $session = app(CockpitService::class)->makeSessionToken(Event::query()->findOrFail(1));
        $this->getJson('/api/cockpit/day-event/schedule?test_clock='.urlencode($session))->assertStatus(422);
        $this->withHeader('X-Cockpit-Token', $clock)->getJson('/api/cockpit/day-event/schedule')->assertUnauthorized();

        // The preview is still open when the day of the event begins.
        Carbon::setTestNow('2026-11-14 09:15:20');
        $this->signIn();
        $this->getJson('/api/cockpit/day-event/schedule?test_clock='.urlencode($clock))
            ->assertOk()
            ->assertJsonPath('clock.time', '10:15:20')
            ->assertJsonPath('clock.test_allowed', false);
        $this->postJson('/api/events/1/cockpit/app-test-clock', ['time' => '15:00', 'day' => 1])->assertStatus(422);
    }

    public function test_a_test_clock_expires_and_fits_one_event_only(): void
    {
        $this->signIn();
        $cockpit = app(CockpitService::class);
        $event = Event::query()->findOrFail(1);
        $token = (string) $cockpit->makeTestClockToken($event, '15:00', 1);

        $other = (new Event)->forceFill(['id' => 2, 'date' => '2026-11-14', 'days' => 1]);
        $this->assertNotNull($cockpit->testClock($event, $token));
        $this->assertNull($cockpit->testClock($other, $token));

        Carbon::setTestNow(now()->addHours(CockpitService::SESSION_TTL_HOURS)->addMinute());
        $this->assertNull($cockpit->testClock($event, $token));
    }

    public function test_the_app_switches_screens_but_does_not_manage_them(): void
    {
        DB::table('slideshow')->insert([
            ['id' => 10, 'name' => 'Vormittag', 'event' => 1],
            ['id' => 11, 'name' => 'Finale', 'event' => 1],
            ['id' => 20, 'name' => 'Fremd', 'event' => 2],
        ]);
        $path = '/api/cockpit/day-event/screens';
        $this->getJson($path)->assertUnauthorized();
        $this->putJson("$path/1", ['slideshow' => 11])->assertUnauthorized();

        $this->signIn();
        $this->getJson($path)
            ->assertOk()
            ->assertJsonPath('screens', [['number' => 1, 'name' => 'Bildschirm 1', 'slideshow_id' => 10, 'livestream' => false]])
            ->assertJsonPath('slideshows.*.id', [11, 10]);
        $this->putJson("$path/1", ['slideshow' => 11, 'name' => 'Umbenannt'])
            ->assertOk()
            ->assertJsonPath('screens', [['number' => 1, 'name' => 'Bildschirm 1', 'slideshow_id' => 11, 'livestream' => false]]);
        $this->getJson('/api/carousel/1/screens/1/state')->assertOk()->assertJsonPath('slideshow_id', 11);

        $this->putJson("$path/1", ['slideshow' => 20])->assertUnprocessable();
        $this->putJson("$path/1", ['name' => 'Nur Name'])->assertUnprocessable();
        $this->putJson("$path/5", ['slideshow' => 10])->assertNotFound();
        $this->postJson($path)->assertMethodNotAllowed();
        $this->deleteJson("$path/2")->assertMethodNotAllowed();
    }

    public function test_the_last_future_round_cannot_be_released(): void
    {
        $future = FirstProgram::FUTURE_8->value;
        DB::table('m_first_program')->insert(['id' => $future, 'name' => 'FUTURE_8', 'sequence' => 2]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => $future]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        foreach ([1, 2, 3] as $round) {
            DB::table('match')->insert(['plan' => 1, 'first_program' => $future, 'round' => $round]);
        }
        $this->signIn();

        $this->getJson('/api/cockpit/day-event/results')
            ->assertOk()
            ->assertJsonPath('future.rounds.*.round', [1, 2]);
        $this->putJson('/api/cockpit/day-event/game-round', ['round' => 3, 'visible' => true])->assertOk();
        $this->putJson('/api/cockpit/day-event/game-round', ['round' => 1, 'visible' => true])
            ->assertOk()
            ->assertJsonPath('rounds.*.visible', [true, false]);

        $this->assertSame([1], json_decode(DB::table('scor_event')->value('public_rounds')));
    }

    private function actingAsUser(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturn(true);
        $this->actingAs($user);
    }

    private function signIn(): void
    {
        $token = (string) $this->postJson('/api/cockpit/day-event/session', ['pin' => '654321'])->assertOk()->json('token');
        $this->withHeader('X-Cockpit-Token', $token);
    }

    private function createSchema(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['event_screen', 'slide', 'slideshow', 'm_season', 'event', 'event_program', 'm_first_program', 'plan', 'match', 'scor_event', 'publication'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('publication', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedTinyInteger('level');
            $table->dateTime('last_change');
        });
        Schema::create('m_season', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedSmallInteger('year');
        });
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedInteger('regional_partner')->nullable();
            $table->unsignedTinyInteger('level')->default(1);
            $table->unsignedInteger('season')->nullable();
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('days')->default(1);
            $table->string('link')->nullable();
            $table->boolean('cockpit_enabled')->default(false);
            $table->text('cockpit_pin')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('logo_stem')->nullable();
            $table->string('color_hex', 6)->nullable();
            $table->integer('sequence')->default(0);
        });
        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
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
        Schema::create('slideshow', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('event');
            $table->integer('transition_time')->default(15);
            $table->boolean('standard')->nullable();
            $table->unique(['event', 'standard']);
        });
        Schema::create('slide', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('slideshow_id');
            $table->integer('order')->default(0);
            $table->boolean('active')->default(true);
        });
        Schema::enableForeignKeyConstraints();
        (require database_path('migrations/2026_12_25_120000_create_event_screen_table.php'))->up();
        (require database_path('migrations/2026_12_30_120000_add_livestream_to_event_screen.php'))->up();
        (require database_path('migrations/2027_01_02_120000_add_order_and_frame_to_slideshow.php'))->up();
    }
}
