<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Services\EventAttentionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ActsAsEventUser;
use Tests\TestCase;

class RoomApiTest extends TestCase
{
    use ActsAsEventUser;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Room API tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->actingAsEventUser([1]);
        $this->mock(EventAttentionService::class)->shouldIgnoreMissing();
        $this->createSchema();

        DB::table('event')->insert(['id' => 1]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('m_room_type')->insert(['id' => 2, 'name' => 'Jury 1']);
        DB::table('extra_block')->insert(['id' => 40, 'plan' => 1, 'name' => 'Mittagessen', 'first_program' => 0]);
        DB::table('team')->insert(['id' => 5, 'event' => 1, 'first_program' => 3, 'name' => 'Alpha']);
        DB::table('team_plan')->insert(['plan' => 1, 'team' => 5, 'team_number_plan' => 1]);
        DB::table('room')->insert([
            ['id' => 1, 'event' => 1, 'name' => 'Aula', 'sequence' => 1],
            ['id' => 2, 'event' => 1, 'name' => 'Mensa', 'sequence' => 2],
        ]);
    }

    public function test_a_new_room_comes_last(): void
    {
        $this->postJson('/api/rooms', ['event' => 1, 'name' => 'A2.03', 'navigation_instruction' => ''])
            ->assertCreated()
            ->assertJson(['name' => 'A2.03', 'sequence' => 3, 'is_accessible' => true]);

        $this->assertSame(['Aula', 'Mensa', 'A2.03'], $this->roomNames());
    }

    public function test_a_room_can_be_changed(): void
    {
        $this->putJson('/api/rooms/1', ['name' => 'Halle', 'navigation_instruction' => '2. Etage', 'is_accessible' => false])
            ->assertOk();

        $this->assertDatabaseHas('room', [
            'id' => 1, 'name' => 'Halle', 'navigation_instruction' => '2. Etage', 'is_accessible' => false,
        ]);

        $this->putJson('/api/rooms/1', ['name' => 'Halle', 'navigation_instruction' => ''])->assertOk();
        $this->assertDatabaseHas('room', ['id' => 1, 'navigation_instruction' => null]);
    }

    public function test_an_empty_or_too_long_name_is_refused(): void
    {
        foreach (['', '   ', str_repeat('x', 101)] as $name) {
            $this->putJson('/api/rooms/1', ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
            $this->postJson('/api/rooms', ['event' => 1, 'name' => $name, 'navigation_instruction' => null])
                ->assertUnprocessable()->assertJsonValidationErrors('name');
        }

        $this->assertSame(['Aula', 'Mensa'], $this->roomNames());
    }

    public function test_rooms_can_be_sorted(): void
    {
        $this->putJson('/api/rooms/update-sequence', [
            'event_id' => 1,
            'rooms' => [['room_id' => 2, 'sequence' => 1], ['room_id' => 1, 'sequence' => 2]],
        ])->assertOk();

        $this->assertSame(['Mensa', 'Aula'], $this->roomNames());
    }

    public function test_an_activity_moves_between_rooms_and_can_be_released(): void
    {
        $this->assignType(2, 1, false);
        $this->assignType(2, 2, false);
        $this->assertSame([2], DB::table('room_type_room')->where('room_type', 2)->pluck('room')->map(fn ($id) => (int) $id)->all());

        $rooms = $this->getJson('/api/events/1/rooms')->assertOk()->json('rooms');
        $this->assertSame([], $rooms[0]['room_types']);
        $this->assertSame('Jury 1', $rooms[1]['room_types'][0]['name']);

        $this->assignType(2, null, false);
        $this->assertDatabaseCount('room_type_room', 0);
    }

    public function test_an_extra_block_can_be_assigned_and_released(): void
    {
        $this->assignType(40, 1, true);
        $rooms = $this->getJson('/api/events/1/rooms')->assertOk()->json('rooms');
        $this->assertSame('Mittagessen', $rooms[0]['extra_blocks'][0]['name']);

        $this->assignType(40, null, true);
        $this->assertDatabaseHas('extra_block', ['id' => 40, 'room' => null]);
    }

    public function test_a_team_can_be_assigned_and_released(): void
    {
        foreach ([1, null] as $room) {
            $this->putJson('/api/rooms/assign-teams', ['team_id' => 5, 'room_id' => $room, 'event' => 1])->assertOk();
            $this->assertDatabaseHas('team_plan', ['team' => 5, 'plan' => 1, 'room' => $room]);
        }
    }

    public function test_several_teams_are_assigned_and_released_together(): void
    {
        DB::table('team')->insert(['id' => 6, 'event' => 1, 'first_program' => 3, 'name' => 'Beta']);
        DB::table('team')->insert(['id' => 7, 'event' => 1, 'first_program' => 3, 'name' => 'Gamma']);

        foreach ([2, null] as $room) {
            $this->putJson('/api/rooms/assign-teams', ['team_ids' => [5, 6], 'room_id' => $room, 'event' => 1])->assertOk();
            $this->assertSame([5 => $room, 6 => $room, 7 => null], DB::table('team_plan')->orderBy('team')->pluck('room', 'team')->all());
        }
        $this->putJson('/api/rooms/assign-teams', ['team_ids' => [], 'room_id' => 1, 'event' => 1])->assertUnprocessable();
    }

    public function test_deleting_a_room_releases_what_was_in_it(): void
    {
        $this->assignType(2, 1, false);
        $this->assignType(40, 1, true);
        $this->putJson('/api/rooms/assign-teams', ['team_id' => 5, 'room_id' => 1, 'event' => 1])->assertOk();

        $this->deleteJson('/api/rooms/1')->assertOk();

        $this->assertSame(['Mensa'], $this->roomNames());
        $this->assertDatabaseCount('room_type_room', 0);
        $this->assertDatabaseHas('extra_block', ['id' => 40, 'room' => null]);
        $this->assertDatabaseHas('team_plan', ['team' => 5, 'room' => null]);
    }

    private function assignType(int $id, ?int $room, bool $extraBlock): void
    {
        $this->putJson('/api/rooms/assign-types', [
            'type_id' => $id, 'room_id' => $room, 'event' => 1, 'extra_block' => $extraBlock,
        ])->assertOk();
    }

    /** @return list<string> */
    private function roomNames(): array
    {
        return array_column($this->getJson('/api/events/1/rooms')->assertOk()->json('rooms'), 'name');
    }

    private function createSchema(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        Schema::dropAllTables();
        DB::statement('PRAGMA foreign_keys = ON');

        Schema::create('event', fn (Blueprint $table) => $table->id());
        Schema::create('plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sequence')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
        });
        Schema::create('m_room_type', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('room', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->string('name', 100);
            $table->text('navigation_instruction')->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->boolean('is_accessible')->default(true);
        });
        Schema::create('room_type_room', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('room_type');
            $table->foreignId('room')->constrained('room')->cascadeOnDelete();
            $table->unsignedInteger('event');
        });
        Schema::create('extra_block', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->string('name');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('room')->nullable();
        });
        Schema::create('team', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->string('name');
        });
        Schema::create('team_plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team');
            $table->unsignedInteger('team_number_plan');
            $table->unsignedInteger('room')->nullable();
            $table->boolean('noshow')->default(false);
        });
    }
}
