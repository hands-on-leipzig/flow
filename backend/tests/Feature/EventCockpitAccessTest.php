<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use App\Support\EventDayClock;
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

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->createSchema();
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'Eigenes', 'date' => '2027-01-30', 'days' => 2],
            ['id' => 2, 'name' => 'Fremdes', 'date' => '2027-01-30', 'days' => 1],
        ]);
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

    public function test_pin_settings_and_reset_are_closed_for_foreign_events(): void
    {
        $this->actingAsUser(admin: false, events: [1]);

        $this->getJson('/api/events/2/cockpit/settings')->assertForbidden();
        $this->putJson('/api/events/2/cockpit/settings', ['enabled' => true])->assertForbidden();
        $this->postJson('/api/events/2/cockpit/reset')->assertForbidden();
    }

    public function test_admin_can_open_every_event_and_set_the_test_clock(): void
    {
        $this->actingAsUser(admin: true, events: []);

        $this->getJson('/api/events/1/cockpit/schedule?test_time=09:15&test_day=2')
            ->assertOk()
            ->assertJsonPath('clock.date', '2027-01-31')
            ->assertJsonPath('clock.time', '09:15:00')
            ->assertJsonPath('clock.day', 2);
        $this->getJson('/api/events/2/cockpit/schedule')->assertOk();
    }

    public function test_test_clock_is_ignored_without_admin(): void
    {
        $this->actingAsUser(admin: false, events: [1]);
        $other = now(EventDayClock::TZ)->addHours(5)->format('H:i');

        $time = $this->getJson("/api/events/1/cockpit/schedule?test_time=$other&test_day=2")
            ->assertOk()
            ->assertJsonPath('clock.day', 1)
            ->json('clock.time');

        $this->assertNotSame($other, substr($time, 0, 5));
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
        foreach (['event', 'event_program', 'm_first_program', 'plan'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('days')->default(1);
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
        });
    }
}
