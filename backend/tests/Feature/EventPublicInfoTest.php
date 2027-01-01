<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use App\Models\EventProgram;
use App\Services\EventPublicInfoService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EventPublicInfoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.draht_api.base_url' => 'http://draht.test', 'services.draht_api.key' => 'test']);
        Schema::disableForeignKeyConstraints();
        foreach (['event_public_info', 'event_calendar', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('country', 2)->nullable();
        });
        Schema::create('event_calendar', function (Blueprint $table) {
            $table->unsignedInteger('event');
            $table->unsignedInteger('sequence');
        });
        DB::table('event')->insert([['id' => 1, 'name' => 'Aachen'], ['id' => 2, 'name' => 'Bonn']]);
        DB::table('event_calendar')->insert(['event' => 1, 'sequence' => 115]);
        (require database_path('migrations/2027_01_01_100000_create_event_public_info_table.php'))->up();
    }

    protected function tearDown(): void
    {
        foreach (['event_public_info', 'event_calendar', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_migration_continues_the_sequence(): void
    {
        $this->assertSame([1 => 116, 2 => 0], DB::table('event_public_info')->pluck('ics_sequence', 'event')->all());
    }

    public function test_draht_answer_is_stored_without_emails(): void
    {
        Http::fake(['*/77/*' => Http::response($this->answer(77, 'Robo'))]);

        app(DrahtController::class)->fetchScheduleData($this->event([2 => 77]), false);

        $raw = DB::table('event_public_info')->where('event', 1)->value('data');
        $this->assertStringNotContainsString('@', $raw);
        $data = app(EventPublicInfoService::class)->decode($raw);
        $this->assertSame('Halle 1, 52062 Aachen', $data['address']);
        $this->assertSame([['contact' => 'Ada Lovelace', 'contact_infos' => 'Mail oder Telefon']], $data['contact']);
        $this->assertSame('Robo', $data['programs'][0]['teams'][0]['name']);
        $this->assertSame(2, $data['programs'][0]['scheduledata']['quali_spots']);
    }

    public function test_program_without_answer_keeps_its_last_state(): void
    {
        Http::fakeSequence('*/77/*')->push($this->answer(77, 'Robo'))->push(['address' => null] + $this->answer(77, 'Neu'));
        Http::fakeSequence('*/78/*')->push($this->answer(78, 'Glow'))->push('', 500);
        $draht = app(DrahtController::class);

        $draht->fetchScheduleData($this->event([2 => 77, 3 => 78]), false);
        $draht->fetchScheduleData($this->event([2 => 77, 3 => 78]), false);

        $data = app(EventPublicInfoService::class)->decode(DB::table('event_public_info')->where('event', 1)->value('data'));
        $this->assertSame(['Neu', 'Glow'], array_map(fn ($p) => $p['teams'][0]['name'], $data['programs']));
        $this->assertSame('Halle 1, 52062 Aachen', $data['address']);
    }

    public function test_total_outage_and_missing_table_change_nothing(): void
    {
        Http::fakeSequence('*')->push($this->answer(77, 'Robo'))->push('', 500)->push($this->answer(77, 'Robo'));
        $draht = app(DrahtController::class);
        $draht->fetchScheduleData($this->event([2 => 77]), false);
        $before = DB::table('event_public_info')->where('event', 1)->first();
        $this->assertFalse($draht->fetchScheduleData($this->event([2 => 77]), false)['ok']);
        $this->assertEquals($before, DB::table('event_public_info')->where('event', 1)->first());

        Schema::drop('event_public_info');
        $this->assertTrue($draht->fetchScheduleData($this->event([2 => 77]), false)['ok']);
    }

    /** @param array<int, int> $programs */
    private function event(array $programs): Event
    {
        $event = Event::query()->withoutEagerLoads()->findOrFail(1);
        $event->setRelation('programs', $event->newCollection(array_map(function (int $program, int $drahtId) {
            $row = new EventProgram(['first_program' => $program, 'draht_id' => $drahtId]);
            $row->setRelation('firstProgram', null);

            return $row;
        }, array_keys($programs), $programs)));

        return $event;
    }

    /** @return array<string, mixed> */
    private function answer(int $id, string $team): array
    {
        return [
            'id' => $id,
            'capacity_teams' => 8,
            'address' => "Halle 1\r\n52062 Aachen",
            'contact' => [['contact' => 'Ada Lovelace', 'contact_email' => 'ada@example.org', 'contact_infos' => 'Mail ada@example.org oder Telefon']],
            'teams' => [['ref' => '12', 'name' => $team, 'organization' => 'Schule', 'location' => 'Köln', 'coach_email' => 'x@example.org']],
            'quali_spots' => 2,
            'qualifies_to' => ['name' => 'Qualifikation Köln'],
        ];
    }
}
