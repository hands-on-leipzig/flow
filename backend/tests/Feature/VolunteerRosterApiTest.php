<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\EventVolunteerCollectController;
use App\Http\Controllers\Api\EventVolunteerFieldController;
use App\Http\Controllers\Api\EventStaffingAssignmentController;
use App\Http\Controllers\Api\EventVolunteerRosterController;
use App\Models\Event;
use App\Models\EventStaffingRole;
use App\Models\EventVolunteerField;
use App\Models\VolunteerPerson;
use App\Services\VolunteerCancellationService;
use App\Support\VolunteerRosterColumns;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VolunteerRosterApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Volunteer roster API tests require sqlite.');
        }

        Carbon::setTestNow('2026-09-02');
        $this->createSchema();
        $this->truncateData();
        $this->seedBase();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_roster_store_and_destroy(): void
    {
        $event = Event::query()->findOrFail(1);
        $controller = app(EventVolunteerRosterController::class);

        $store = $controller->store(
            Request::create('/', 'POST', ['volunteer_person' => 10]),
            $event,
        );
        $this->assertSame(201, $store->getStatusCode());
        $this->assertTrue(
            DB::table('event_volunteer_roster')->where('event', 1)->where('volunteer_person', 10)->exists()
        );

        DB::table('event_staffing_role')->insert([
            'id' => 1,
            'event' => 1,
            'm_role' => null,
            'label' => 'Laufhilfe',
            'min' => 1,
            'best' => 1,
            'sequence' => 1,
        ]);
        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => 1,
            'event_staffing_group' => null,
            'volunteer_person' => 10,
            'created_at' => now(),
        ]);

        $destroy = $controller->destroy($event, VolunteerPerson::query()->findOrFail(10));
        $this->assertSame(200, $destroy->getStatusCode());
        $this->assertFalse(
            DB::table('event_volunteer_roster')->where('event', 1)->where('volunteer_person', 10)->exists()
        );
        $this->assertFalse(
            DB::table('event_staffing_assignment')->where('volunteer_person', 10)->exists()
        );
    }

    public function test_update_detail_validates_shirt_pair(): void
    {
        $this->seedRoster();
        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $controller = app(EventVolunteerRosterController::class);

        $bad = $controller->updateDetail(
            Request::create('/', 'PATCH', ['t_shirt_cut' => 'maenner', 't_shirt_size' => null]),
            $event,
            $person,
        );
        $this->assertSame(422, $bad->getStatusCode());

        $ok = $controller->updateDetail(
            Request::create('/', 'PATCH', [
                't_shirt_cut' => 'maenner',
                't_shirt_size' => 'L',
                'meal' => 'standard',
            ]),
            $event,
            $person,
        );
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('L', $ok->getData(true)['detail']['t_shirt_size']);
    }

    public function test_update_custom_batch_and_unknown_key(): void
    {
        $this->seedRoster();
        DB::table('event_volunteer_field')->insert([
            'id' => 1,
            'event' => 1,
            'field_key' => 'parkplatz',
            'label' => 'Parkplatz',
            'type' => 'text',
            'options' => null,
            'sequence' => 1,
            'public_form' => false,
        ]);

        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $controller = app(EventVolunteerRosterController::class);

        $unknown = $controller->updateCustom(
            Request::create('/', 'PATCH', ['fields' => ['missing' => 'x']]),
            $event,
            $person,
        );
        $this->assertSame(422, $unknown->getStatusCode());

        $ok = $controller->updateCustom(
            Request::create('/', 'PATCH', ['fields' => ['parkplatz' => 'P1']]),
            $event,
            $person,
        );
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('P1', $ok->getData(true)['custom']['parkplatz']);

        $clear = $controller->updateCustom(
            Request::create('/', 'PATCH', ['fields' => ['parkplatz' => null]]),
            $event,
            $person,
        );
        $this->assertSame(200, $clear->getStatusCode());
        $this->assertNull($clear->getData(true)['custom']['parkplatz']);
        $this->assertFalse(
            DB::table('event_volunteer_field_value')->where('event_volunteer_field', 1)->exists()
        );
    }

    public function test_collect_meal_off_clears_and_omits_column(): void
    {
        $this->seedRoster();
        DB::table('event_volunteer_roster_detail')->insert([
            'event_volunteer_roster' => 100,
            't_shirt_cut' => 'maenner',
            't_shirt_size' => 'M',
            'meal' => 'standard',
            'photo_consent' => null,
            'updated_at' => now(),
        ]);

        $event = Event::query()->findOrFail(1);
        // JSON/body false must be accepted (Laravel has() treats false as missing).
        $request = Request::create('/', 'PATCH');
        $request->merge(['meal' => false]);
        $cleared = app(EventVolunteerCollectController::class)->update($request, $event);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertFalse($cleared->getData(true)['collect']['meal']);
        $this->assertGreaterThanOrEqual(1, $cleared->getData(true)['cleared']['meal_cleared']);
        $this->assertNull(
            DB::table('event_volunteer_roster_detail')->where('event_volunteer_roster', 100)->value('meal')
        );

        $columns = VolunteerRosterColumns::tablePayloadForEvent(1);
        $this->assertNull(collect($columns)->firstWhere('key', 'meal'));
        $this->assertNotNull(collect($columns)->firstWhere('key', 't_shirt'));
    }

    public function test_photo_consent_saves_alone_when_shirt_and_meal_are_off(): void
    {
        $this->seedRoster();
        DB::table('event')->where('id', 1)->update(['volunteer_collect_t_shirt' => false, 'collect_meal' => false]);

        $response = app(EventVolunteerRosterController::class)->updateDetail(
            Request::create('/', 'PATCH', ['photo_consent' => true]),
            Event::query()->findOrFail(1),
            VolunteerPerson::query()->findOrFail(10),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['detail']['photo_consent']);
    }

    public function test_update_detail_keeps_fields_that_are_not_sent(): void
    {
        $this->seedRoster();
        DB::table('event_volunteer_roster_detail')->insert([
            'event_volunteer_roster' => 100,
            't_shirt_cut' => 'maenner',
            't_shirt_size' => 'M',
            'meal' => 'standard',
            'photo_consent' => null,
            'updated_at' => now(),
        ]);

        $detail = app(EventVolunteerRosterController::class)->updateDetail(
            Request::create('/', 'PATCH', ['photo_consent' => false]),
            Event::query()->findOrFail(1),
            VolunteerPerson::query()->findOrFail(10),
        )->getData(true)['detail'];

        $this->assertSame(['maenner', 'M', 'standard', false], [
            $detail['t_shirt_cut'], $detail['t_shirt_size'], $detail['meal'], $detail['photo_consent'],
        ]);
    }

    public function test_last_change_counts_answers_but_not_personal_data(): void
    {
        $this->seedRoster();
        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $controller = app(EventVolunteerRosterController::class);
        $field = EventVolunteerField::create([
            'event' => 1, 'field_key' => 'parkplatz', 'label' => 'Parkplatz', 'type' => 'text', 'options' => null, 'sequence' => 1,
        ]);
        $lastChanged = fn () => $controller->index($event)->getData(true)['roster'][0]['last_changed_at'];

        $person->update(['mobile' => '+491701234567']);
        $this->assertNull($lastChanged());

        $this->travelTo('2026-10-01 10:00:00');
        $controller->updateDetail(Request::create('/', 'PATCH', ['photo_consent' => true]), $event, $person);
        $this->assertStringStartsWith('2026-10-01T10:00:00', $lastChanged());

        $this->travelTo('2026-10-02 10:00:00');
        $controller->updateCustom(Request::create('/', 'PATCH', ['fields' => ['parkplatz' => 'P1']]), $event, $person);
        $this->assertStringStartsWith('2026-10-02T10:00:00', $lastChanged());

        $this->travelTo('2026-10-03 10:00:00');
        $cleared = $controller->updateCustom(Request::create('/', 'PATCH', ['fields' => ['parkplatz' => null]]), $event, $person);
        $this->assertStringStartsWith('2026-10-03T10:00:00', $cleared->getData(true)['last_changed_at']);
        $this->assertTrue($controller->index($event)->getData(true)['roster'][0]['detail']['photo_consent']);
    }

    public function test_roster_shows_role_and_message_of_the_accepted_inquiry(): void
    {
        $this->seedRoster();
        foreach ([['Jury', 'accepted', 10], ['Check-in', 'pending', null]] as [$role, $status, $person]) {
            DB::table('volunteer_inquiry')->insert([
                'event' => 1, 'volunteer_person' => $person, 'role' => $role, 'message' => 'Erst ab 10 Uhr', 'status' => $status,
            ]);
        }

        $entry = app(EventVolunteerRosterController::class)
            ->index(Event::query()->findOrFail(1))->getData(true)['roster'][0];

        $this->assertSame(['role' => 'Jury', 'message' => 'Erst ab 10 Uhr'], $entry['inquiry']);
    }

    public function test_cancellation_removes_roles_blocks_assigning_and_can_be_taken_back(): void
    {
        $this->seedRoster();
        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $role = EventStaffingRole::query()->create([
            'event' => 1, 'label' => 'Springer', 'min' => 0, 'best' => 1, 'sequence' => 1, 'surplus' => false,
        ]);
        $assign = fn () => app(EventStaffingAssignmentController::class)
            ->storeOnRole(Request::create('/', 'POST', ['volunteer_person' => 10]), $event, $role)->getStatusCode();
        $cancel = fn (bool $cancelled) => app(EventVolunteerRosterController::class)
            ->updateCancellation(Request::create('/', 'PUT', ['cancelled' => $cancelled]), $event, $person)->getData(true)['cancelled_at'];

        $this->assertContains($assign(), [200, 201]);
        $this->assertNotNull($cancel(true));
        $this->assertDatabaseMissing('event_staffing_assignment', ['volunteer_person' => 10]);
        $entry = app(EventVolunteerRosterController::class)->index($event)->getData(true)['roster'][0];
        $this->assertNotNull($entry['cancelled_at']);
        $this->assertSame(422, $assign());

        $this->assertNull($cancel(false));
        $this->assertContains($assign(), [200, 201]);
    }

    public function test_cancellation_works_without_a_roster_entry_and_only_for_this_event(): void
    {
        DB::table('event')->insert(['id' => 2, 'name' => 'Anderes', 'slug' => 'anderes', 'regional_partner' => 1, 'date' => '2026-10-02']);
        $controller = app(EventVolunteerRosterController::class);
        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $cancellations = app(VolunteerCancellationService::class);
        $cancel = fn (bool $cancelled) => $controller
            ->updateCancellation(Request::create('/', 'PUT', ['cancelled' => $cancelled]), $event, $person);

        $this->assertNotNull($cancel(true)->getData(true)['cancelled_at']);
        $this->assertSame([10], array_keys($cancellations->datesByPerson(1)));
        $this->assertSame([], $cancellations->datesByPerson(2));
        $this->assertDatabaseCount('event_volunteer_roster', 0);

        $this->assertNull($cancel(false)->getData(true)['cancelled_at']);
        $this->assertSame([], $cancellations->datesByPerson(1));

        DB::table('volunteer_person')->where('id', 10)->update(['regional_partner' => 2]);
        $person->refresh();
        $this->assertSame(422, $cancel(true)->getStatusCode());
        $this->assertSame([], $cancellations->datesByPerson(1));
    }

    public function test_cancellation_survives_leaving_the_roster_until_it_is_withdrawn(): void
    {
        $this->seedRoster();
        $controller = app(EventVolunteerRosterController::class);
        $event = Event::query()->findOrFail(1);
        $person = VolunteerPerson::query()->findOrFail(10);
        $cancellations = app(VolunteerCancellationService::class);
        $store = fn (array $extra = []) => $controller
            ->store(Request::create('/', 'POST', ['volunteer_person' => 10] + $extra), $event)->getStatusCode();

        $controller->updateCancellation(Request::create('/', 'PUT', ['cancelled' => true]), $event, $person);
        $date = $cancellations->dateFor(1, 10);
        Carbon::setTestNow('2026-09-05');
        $controller->destroy($event, $person);

        $this->assertDatabaseCount('event_volunteer_roster', 0);
        $this->assertEquals($date, $cancellations->dateFor(1, 10));
        $this->assertSame(422, $store());
        $this->assertDatabaseCount('event_volunteer_roster', 0);

        $this->assertSame(201, $store(['withdraw_cancellation' => true]));
        $this->assertNull($cancellations->dateFor(1, 10));
        $this->assertNull($controller->index($event)->getData(true)['roster'][0]['cancelled_at']);

        $controller->destroy($event, $person);
        $this->assertNull($cancellations->dateFor(1, 10));
    }

    public function test_local_role_may_have_min_zero_but_needs_an_ideal(): void
    {
        $this->seedRoster();
        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);
        $store = fn (int $min, int $best) => $controller->storeLocalRole(
            Request::create('/', 'POST', ['label' => 'Springer', 'min' => $min, 'best' => $best]),
            $event,
        );

        $this->assertSame(201, $store(0, 1)->getStatusCode());
        $this->assertDatabaseHas('event_staffing_role', ['label' => 'Springer', 'min' => 0, 'best' => 1]);
        $this->expectException(ValidationException::class);
        $store(0, 0);
    }

    public function test_column_question_is_optional_and_kept_apart_from_the_label(): void
    {
        $event = Event::query()->findOrFail(1);
        $controller = app(EventVolunteerFieldController::class);

        $created = $controller->store(
            Request::create('/', 'POST', ['label' => 'Vorabend', 'question' => ' Kommt ihr am Vorabend? ', 'type' => 'boolean']),
            $event,
        );
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('Kommt ihr am Vorabend?', $created->getData(true)['field']['question']);
        $id = $created->getData(true)['field']['id'];
        $patch = fn (array $data) => $controller->update(
            Request::create('/', 'PATCH', $data),
            $event,
            EventVolunteerField::query()->findOrFail($id),
        );

        $renamed = $patch(['label' => 'Anreise'])->getData(true)['field'];
        $this->assertSame(['Anreise', 'Kommt ihr am Vorabend?'], [$renamed['label'], $renamed['question']]);

        $this->assertContains('Anreise', array_column(VolunteerRosterColumns::tablePayloadForEvent(1), 'label'));
        $this->assertContains('Anreise', array_column(VolunteerRosterColumns::exportDefinitionsForEvent(1), 'label'));

        $this->assertSame(422, $patch(['question' => str_repeat('x', 256)])->getStatusCode());
        $this->assertSame('Neu?', $patch(['question' => 'Neu?'])->getData(true)['field']['question']);
        $this->assertNull($patch(['question' => ''])->getData(true)['field']['question']);

        $plain = $controller->store(Request::create('/', 'POST', ['label' => 'Ohne', 'type' => 'text']), $event);
        $this->assertNull($plain->getData(true)['field']['question']);
    }

    public function test_field_public_form_checklist_and_type_immutable(): void
    {
        $event = Event::query()->findOrFail(1);
        $fieldController = app(EventVolunteerFieldController::class);

        $created = $fieldController->store(
            Request::create('/', 'POST', ['label' => 'Interne Notiz', 'type' => 'text']),
            $event,
        );
        $this->assertSame(201, $created->getStatusCode());
        $fieldId = $created->getData(true)['field']['id'];
        $this->assertFalse($created->getData(true)['field']['public_form']);

        $typeChange = $fieldController->update(
            Request::create('/', 'PATCH', ['label' => 'Interne Notiz', 'type' => 'boolean']),
            $event,
            EventVolunteerField::query()->findOrFail($fieldId),
        );
        $this->assertSame(422, $typeChange->getStatusCode());

        $checklist = $fieldController->replacePublicForm(
            Request::create('/', 'PUT', ['field_keys' => ['interne_notiz']]),
            $event,
        );
        $this->assertSame(200, $checklist->getStatusCode());
        $this->assertTrue(
            collect($checklist->getData(true)['fields'])->firstWhere('field_key', 'interne_notiz')['public_form']
        );

        $indexed = $fieldController->index($event);
        $this->assertSame(200, $indexed->getStatusCode());
        $indexPayload = $indexed->getData(true);
        $this->assertTrue($indexPayload['collect']['t_shirt']);
        $this->assertTrue($indexPayload['collect']['meal']);
        $indexedField = collect($indexPayload['fields'])->firstWhere('field_key', 'interne_notiz');
        $this->assertNotNull($indexedField);
        $this->assertSame(0, $indexedField['usage_count']);
        $this->assertTrue($indexedField['public_form']);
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
            'date' => '2026-09-02',
            'days' => 1,
            'public_volunteer_data_entry' => true,
            'volunteer_collect_t_shirt' => true,
            'collect_meal' => true,
        ]);
        DB::table('volunteer_person')->insert([
            'id' => 10,
            'regional_partner' => 1,
            'first_name' => 'Max',
            'last_name' => 'Muster',
            'email' => 'max@example.com',
            'mobile' => null,
            'organization' => null,
            'updated_at' => now(),
        ]);
        DB::table('event_volunteer_meal_option')->insert([
            ['event' => 1, 'value' => 'standard', 'label' => 'Standard', 'sequence' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['event' => 1, 'value' => 'vegetarisch', 'label' => 'Vegetarisch', 'sequence' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seedRoster(): void
    {
        DB::table('event_volunteer_roster')->insert([
            'id' => 100,
            'event' => 1,
            'volunteer_person' => 10,
            'created_at' => now(),
        ]);
    }

    private function truncateData(): void
    {
        foreach ([
            'event_staffing_assignment',
            'event_staffing_group',
            'event_staffing_role',
            'event_volunteer_field_value',
            'event_volunteer_field',
            'event_volunteer_roster_detail',
            'volunteer_inquiry',
            'event_volunteer_roster',
            'event_volunteer_cancellation',
            'event_volunteer_meal_option',
            'volunteer_person',
            'event',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    /** @param array<string, string> $columns name => Blueprint method */
    private function addMissingColumns(string $table, array $columns): void
    {
        foreach ($columns as $name => $type) {
            if (! Schema::hasColumn($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->{$type}($name)->nullable());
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
                $table->boolean('public_volunteer_data_entry')->default(false);
                $table->boolean('volunteer_collect_t_shirt')->default(true);
                $table->boolean('collect_meal')->default(true);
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
                $table->string('first_name');
                $table->string('last_name');
                $table->string('email')->nullable();
                $table->string('mobile')->nullable();
                $table->string('organization')->nullable();
                $table->timestamp('updated_at')->nullable();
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
        if (! Schema::hasTable('volunteer_inquiry')) {
            Schema::create('volunteer_inquiry', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('volunteer_person')->nullable();
                $table->string('role');
                $table->text('message')->nullable();
                $table->string('status')->default('pending');
            });
        }

        if (! Schema::hasTable('event_volunteer_roster_detail')) {
            Schema::create('event_volunteer_roster_detail', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_volunteer_roster');
                $table->string('t_shirt_cut', 20)->nullable();
                $table->string('t_shirt_size', 10)->nullable();
                $table->string('meal', 30)->nullable();
                $table->boolean('photo_consent')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique('event_volunteer_roster');
            });
        }
        if (! Schema::hasTable('event_volunteer_meal_option')) {
            Schema::create('event_volunteer_meal_option', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->string('value', 64);
                $table->string('label', 120);
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('event_volunteer_field')) {
            Schema::create('event_volunteer_field', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->string('field_key', 64);
                $table->string('label', 120);
                $table->string('question')->nullable();
                $table->string('type', 20);
                $table->json('options')->nullable();
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->boolean('public_form')->default(false);
                $table->boolean('check_in_show')->default(false);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('event_volunteer_field_value')) {
            Schema::create('event_volunteer_field_value', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_volunteer_roster');
                $table->unsignedInteger('event_volunteer_field');
                $table->text('value')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
        if (! Schema::hasTable('m_role')) {
            Schema::create('m_role', function (Blueprint $table) {
                $table->increments('id');
            });
        }
        // Other tests may have created these tables with fewer columns.
        $this->addMissingColumns('m_role', [
            'name' => 'string', 'first_program' => 'unsignedInteger', 'sequence' => 'unsignedInteger',
        ]);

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
        $this->addMissingColumns('event_staffing_role', ['ui_description' => 'text']);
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
