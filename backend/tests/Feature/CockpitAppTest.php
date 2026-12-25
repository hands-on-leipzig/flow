<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Services\CockpitService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $this->putJson('/api/cockpit/day-event/game-rounds', ['rounds' => [1, 3]])
            ->assertOk()
            ->assertJsonPath('rounds.*.visible', [true, false]);

        $this->assertSame([1], json_decode(DB::table('scor_event')->value('public_rounds')));
    }

    private function signIn(): void
    {
        $token = (string) $this->postJson('/api/cockpit/day-event/session', ['pin' => '654321'])->assertOk()->json('token');
        $this->withHeader('X-Cockpit-Token', $token);
    }

    private function createSchema(): void
    {
        foreach (['m_season', 'event', 'event_program', 'm_first_program', 'plan', 'match', 'scor_event'] as $table) {
            Schema::dropIfExists($table);
        }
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
    }
}
