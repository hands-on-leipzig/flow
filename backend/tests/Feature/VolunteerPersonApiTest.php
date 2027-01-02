<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\VolunteerPersonController;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\Event;
use App\Models\User;
use App\Models\VolunteerPerson;
use App\Services\VolunteerPersonImportService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class VolunteerPersonApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Volunteer person API tests require sqlite.');
        }

        Carbon::setTestNow('2026-09-20');
        $this->createSchema();
        $this->truncateData();
        $this->seedBase();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_store_allows_shared_email_and_null_email(): void
    {
        $event = Event::query()->findOrFail(1);
        $controller = app(VolunteerPersonController::class);

        $first = $controller->store(
            Request::create('/', 'POST', [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'shared@example.com',
            ]),
            $event,
        );
        $this->assertSame(201, $first->getStatusCode());

        $second = $controller->store(
            Request::create('/', 'POST', [
                'first_name' => 'Charles',
                'last_name' => 'Babbage',
                'email' => 'shared@example.com',
            ]),
            $event,
        );
        $this->assertSame(201, $second->getStatusCode());

        $without = $controller->store(
            Request::create('/', 'POST', [
                'first_name' => 'Grace',
                'last_name' => 'Hopper',
                'email' => '',
            ]),
            $event,
        );
        $this->assertSame(201, $without->getStatusCode());
        $this->assertNull($without->getData(true)['person']['email']);

        $this->assertSame(3, VolunteerPerson::query()->count());
        $this->assertSame(
            2,
            VolunteerPerson::query()->where('email', 'shared@example.com')->count(),
        );
        $this->assertSame(1, VolunteerPerson::query()->whereNull('email')->count());
    }

    public function test_import_creates_shared_and_missing_emails(): void
    {
        $event = Event::query()->findOrFail(1);
        $controller = app(VolunteerPersonController::class);

        $response = $controller->import(
            Request::create('/', 'POST', [
                'dry_run' => false,
                'rows' => [
                    ['first_name' => 'Ada', 'last_name' => 'One', 'email' => 'dup@example.com'],
                    ['first_name' => 'Ada', 'last_name' => 'Two', 'email' => 'dup@example.com'],
                    ['first_name' => 'No', 'last_name' => 'Mail', 'email' => null],
                ],
            ]),
            $event,
            app(VolunteerPersonImportService::class),
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame(3, $payload['created']);
        $this->assertSame(0, $payload['skipped']);
        $this->assertSame(3, VolunteerPerson::query()->count());
        $this->assertSame(2, VolunteerPerson::query()->where('email', 'dup@example.com')->count());
        $this->assertSame(1, VolunteerPerson::query()->whereNull('email')->count());
    }

    public function test_people_are_closed_for_accounts_of_other_events(): void
    {
        $this->seedPerson(1);
        $this->actingAsUser(admin: false, events: [], partners: []);

        $this->getJson('/api/events/1/volunteers')->assertForbidden();
        $this->putJson('/api/volunteers/1', ['first_name' => 'X'])->assertForbidden();
        $this->deleteJson('/api/volunteers/1')->assertForbidden();
        $this->assertSame('Ada', VolunteerPerson::query()->find(1)?->first_name);
    }

    public function test_people_are_open_for_own_partner_and_for_admins(): void
    {
        $this->seedPerson(1);

        $this->actingAsUser(admin: false, events: [1], partners: [1]);
        $this->getJson('/api/events/1/volunteers')->assertOk();
        $this->putJson('/api/volunteers/1', ['first_name' => 'Eigene'])->assertOk();

        $this->actingAsUser(admin: true, events: [], partners: []);
        $this->getJson('/api/events/1/volunteers')->assertOk();
        $this->putJson('/api/volunteers/1', ['first_name' => 'Admin'])->assertOk();
    }

    public function test_every_planner_route_with_volunteer_data_checks_access(): void
    {
        $open = collect(Route::getRoutes())
            ->filter(fn ($route) => preg_match('#^api/(events/\{event\}/(volunteer|staffing)|volunteers/)#', $route->uri()) === 1)
            ->reject(fn ($route) => array_intersect(['event.access', 'volunteer.access'], $route->gatherMiddleware()) !== [])
            ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
            ->values()
            ->all();

        $this->assertSame([], $open);
    }

    public function test_delete_names_the_events_that_block_it(): void
    {
        $this->seedPerson(1);
        $this->seedPerson(2);
        DB::table('event')->insert([
            'id' => 2, 'name' => 'Chur', 'slug' => 'chur', 'regional_partner' => 1,
            'level' => 1, 'season' => 1, 'date' => '2025-11-28', 'days' => 1,
        ]);
        foreach ([1, 2] as $eventId) {
            DB::table('event_volunteer_roster')->insert(['event' => $eventId, 'volunteer_person' => 1, 'created_at' => now()]);
        }
        $this->actingAsUser(admin: false, events: [1], partners: [1]);

        $this->getJson('/api/events/1/volunteers')
            ->assertOk()
            ->assertJsonPath('people.0.on_roster', true)
            ->assertJsonPath('people.0.other_rosters', ['Chur (28.11.2025)'])
            ->assertJsonPath('people.1.other_rosters', []);
        $this->deleteJson('/api/volunteers/1')
            ->assertStatus(409)
            ->assertJsonPath('error', 'Löschen nicht möglich: Steht auf der Helfer:innenliste von Test (20.09.2026), Chur (28.11.2025).');
        $this->deleteJson('/api/volunteers/2')->assertOk();
        $this->assertNull(VolunteerPerson::query()->find(2));
    }

    public function test_people_show_cancellations_of_this_event_and_stay_deletable(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->seedPerson($id);
        }
        DB::table('event_volunteer_cancellation')->insert(['event' => 1, 'volunteer_person' => 1, 'cancelled_at' => now()]);
        DB::table('event_volunteer_roster')->insert(['event' => 1, 'volunteer_person' => 2, 'created_at' => now(), 'cancelled_at' => now()]);
        $this->actingAsUser(admin: false, events: [1], partners: [1]);

        $people = collect($this->getJson('/api/events/1/volunteers')->assertOk()->json('people'))->keyBy('id');

        $this->assertNotNull($people[1]['cancelled_at']);
        $this->assertFalse($people[1]['on_roster']);
        $this->assertNotNull($people[2]['cancelled_at']);
        $this->assertTrue($people[2]['on_roster']);
        $this->assertNull($people[3]['cancelled_at']);
        $this->deleteJson('/api/volunteers/1')->assertOk();
    }

    public function test_import_skips_people_who_exist_already(): void
    {
        $this->seedPerson(1, ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com']);
        $this->seedPerson(2, ['first_name' => 'Max', 'last_name' => 'Ohne', 'email' => null]);
        $this->actingAsUser(admin: false, events: [1], partners: [1]);
        $rows = [
            ['first_name' => ' ada ', 'last_name' => 'LOVELACE', 'email' => 'Ada@example.com'],
            ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'other@example.com'],
            ['first_name' => 'Max', 'last_name' => 'Ohne', 'email' => 'max@example.com'],
            ['first_name' => 'Eva', 'last_name' => 'Neu', 'email' => 'ada@example.com'],
            ['first_name' => 'Eva', 'last_name' => 'Neu', 'email' => null],
        ];
        $actions = ['duplicate', 'create', 'duplicate', 'create', 'duplicate'];

        $preview = $this->postJson('/api/events/1/volunteers/import', ['dry_run' => true, 'rows' => $rows])->assertOk();
        $this->assertSame($actions, array_column($preview->json('results'), 'action'));
        $this->assertSame(2, VolunteerPerson::query()->count());

        $rows[2]['create_anyway'] = true;
        $this->postJson('/api/events/1/volunteers/import', ['dry_run' => false, 'rows' => $rows])
            ->assertOk()
            ->assertJsonPath('created', 3)
            ->assertJsonPath('skipped', 2);
        $this->assertSame(5, VolunteerPerson::query()->count());
    }

    private function seedPerson(int $id, array $overrides = []): void
    {
        DB::table('volunteer_person')->insert([
            'id' => $id,
            'regional_partner' => 1,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ]);
    }

    /**
     * @param  list<int>  $events
     * @param  list<int>  $partners
     */
    private function actingAsUser(bool $admin, array $events, array $partners): void
    {
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => in_array($id, $events, true));
        $user->shouldReceive('hasRegionalPartnerAccess')->andReturnUsing(fn (int $id) => in_array($id, $partners, true));
        $this->actingAs($user);
    }

    private function seedBase(): void
    {
        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Test',
            'slug' => 'test',
            'regional_partner' => 1,
            'level' => 1,
            'season' => 1,
            'date' => '2026-09-20',
            'days' => 1,
        ]);
    }

    private function truncateData(): void
    {
        foreach ([
            'event_staffing_assignment',
            'event_staffing_group',
            'event_staffing_role',
            'event_volunteer_roster',
            'event_volunteer_cancellation',
            'volunteer_person',
            'event',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function createSchema(): void
    {
        if (! Schema::hasTable('event')) {
            Schema::create('event', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('name');
                $table->string('slug')->nullable();
                $table->unsignedInteger('regional_partner')->nullable();
                $table->unsignedTinyInteger('level')->default(1);
                $table->unsignedInteger('season')->nullable();
                $table->date('date')->nullable();
                $table->unsignedTinyInteger('days')->default(1);
            });
        }

        if (! Schema::hasTable('m_first_program')) {
            Schema::create('m_first_program', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('name')->nullable();
                $table->unsignedSmallInteger('sequence')->default(0);
            });
        }

        if (! Schema::hasTable('event_program')) {
            Schema::create('event_program', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('first_program')->nullable();
            });
        }

        if (! Schema::hasTable('volunteer_person')) {
            Schema::create('volunteer_person', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('regional_partner');
                $table->unsignedInteger('draht_id')->nullable();
                $table->string('first_name');
                $table->string('last_name');
                $table->string('email')->nullable();
                $table->string('mobile')->nullable();
                $table->string('organization')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('event_volunteer_cancellation')) {
            Schema::create('event_volunteer_cancellation', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('volunteer_person');
                $table->timestamp('cancelled_at')->nullable();
            });
        }
        if (! Schema::hasTable('event_volunteer_roster')) {
            Schema::create('event_volunteer_roster', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('volunteer_person');
                $table->timestamp('created_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
            });
        }

        if (! Schema::hasTable('m_role')) {
            Schema::create('m_role', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->unsignedInteger('first_program')->nullable();
            });
        } elseif (! Schema::hasColumn('m_role', 'first_program')) {
            Schema::table('m_role', function (Blueprint $table) {
                $table->unsignedInteger('first_program')->nullable();
            });
        }

        if (! Schema::hasTable('m_season')) {
            Schema::create('m_season', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->string('year')->nullable();
            });
        }

        if (! Schema::hasTable('event_staffing_role')) {
            Schema::create('event_staffing_role', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('m_role')->nullable();
                $table->string('label')->nullable();
                $table->string('group_label')->nullable();
                $table->unsignedSmallInteger('min')->default(0);
                $table->unsignedSmallInteger('best')->default(0);
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->boolean('surplus')->default(false);
            });
        }

        if (! Schema::hasTable('event_staffing_group')) {
            Schema::create('event_staffing_group', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_staffing_role');
                $table->unsignedSmallInteger('group_index')->default(1);
                $table->boolean('surplus')->default(false);
            });
        }

        if (! Schema::hasTable('event_staffing_assignment')) {
            Schema::create('event_staffing_assignment', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_staffing_role');
                $table->unsignedInteger('event_staffing_group')->nullable();
                $table->unsignedInteger('volunteer_person');
                $table->timestamp('created_at')->nullable();
            });
        }
    }
}
