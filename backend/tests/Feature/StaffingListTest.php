<?php

namespace Tests\Feature;

use App\Print\StaffingListAssembler;
use App\Print\StaffingListTcpdfRenderer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StaffingListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('event', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            $t->integer('level')->nullable();
            $t->date('date')->nullable();
        });
        Schema::create('plan', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('event');
        });
        Schema::create('m_parameter', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name');
            $t->string('value')->nullable();
        });
        Schema::create('plan_param_value', function (Blueprint $t) {
            $t->integer('plan');
            $t->integer('parameter');
            $t->string('set_value')->nullable();
        });
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        Schema::create('m_first_program', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->integer('sequence');
        });
        Schema::create('event_program', function (Blueprint $t) {
            $t->integer('event');
            $t->integer('first_program');
        });
        Schema::create('m_role', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name');
            $t->integer('first_program')->nullable();
            $t->integer('sequence')->default(0);
        });
        Schema::create('event_staffing_role', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('event');
            $t->integer('m_role')->nullable();
            $t->string('label')->nullable();
            $t->string('group_label')->nullable();
            $t->boolean('surplus')->default(false);
        });
        Schema::create('event_staffing_group', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('event_staffing_role');
            $t->integer('group_index')->default(1);
            $t->boolean('surplus')->default(false);
        });
        Schema::create('event_staffing_assignment', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('event_staffing_group')->nullable();
            $t->integer('event_staffing_role')->nullable();
            $t->integer('volunteer_person');
        });
        Schema::create('volunteer_person', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('first_name');
            $t->string('last_name');
        });
        Schema::create('event_volunteer_roster', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('event');
            $t->integer('volunteer_person');
            $t->timestamp('cancelled_at')->nullable();
        });

        DB::table('event')->insert(['id' => 1, 'name' => 'Test', 'level' => 1]);
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'Explore', 'sequence' => 2],
            ['id' => 3, 'name' => 'Challenge', 'sequence' => 3],
        ]);
        DB::table('event_program')->insert([['event' => 1, 'first_program' => 3], ['event' => 1, 'first_program' => 2]]);
        DB::table('m_role')->insert([
            ['id' => 4, 'name' => 'Juror:in', 'first_program' => 3, 'sequence' => 11],
            ['id' => 5, 'name' => 'Schiedsrichter:in', 'first_program' => 3, 'sequence' => 21],
            ['id' => 9, 'name' => 'Gutachter:in', 'first_program' => 2, 'sequence' => 11],
            ['id' => 27, 'name' => 'Jury-Verantwortliche:r', 'first_program' => 3, 'sequence' => 10],
            ['id' => 32, 'name' => 'Gutachter:innen-Verantwortliche:r', 'first_program' => 2, 'sequence' => 10],
        ]);
        // Challenge: jury (2 groups) and referees (no one), Explore: experts (1 group)
        DB::table('event_staffing_role')->insert([
            ['id' => 1, 'event' => 1, 'm_role' => 4, 'group_label' => 'Jury-Gruppe'],
            ['id' => 2, 'event' => 1, 'm_role' => 5, 'group_label' => 'Robot-Game Tisch'],
            ['id' => 3, 'event' => 1, 'm_role' => 9, 'group_label' => 'Gutachter:innen-Gruppe'],
            ['id' => 6, 'event' => 1, 'm_role' => 27, 'group_label' => null],
        ]);
        DB::table('event_staffing_group')->insert([
            ['id' => 1, 'event_staffing_role' => 1, 'group_index' => 1, 'surplus' => false],
            ['id' => 2, 'event_staffing_role' => 1, 'group_index' => 2, 'surplus' => false],
            ['id' => 3, 'event_staffing_role' => 2, 'group_index' => 1, 'surplus' => false],
            ['id' => 4, 'event_staffing_role' => 3, 'group_index' => 1, 'surplus' => false],
            ['id' => 5, 'event_staffing_role' => 1, 'group_index' => 3, 'surplus' => true],
        ]);
        DB::table('volunteer_person')->insert([
            ['id' => 1, 'first_name' => 'Zoe', 'last_name' => 'Adam'],
            ['id' => 2, 'first_name' => 'Anna', 'last_name' => 'Zander'],
            ['id' => 3, 'first_name' => 'Bea', 'last_name' => 'Berg'],
            ['id' => 4, 'first_name' => 'Cem', 'last_name' => 'Weg'],
        ]);
        DB::table('event_volunteer_roster')->insert([
            ['event' => 1, 'volunteer_person' => 1, 'cancelled_at' => null],
            ['event' => 1, 'volunteer_person' => 2, 'cancelled_at' => null],
            ['event' => 1, 'volunteer_person' => 3, 'cancelled_at' => null],
            ['event' => 1, 'volunteer_person' => 4, 'cancelled_at' => now()],
        ]);
        DB::table('event_staffing_assignment')->insert([
            ['event_staffing_group' => 1, 'volunteer_person' => 2],
            ['event_staffing_group' => 1, 'volunteer_person' => 1],
            ['event_staffing_group' => 1, 'volunteer_person' => 4],
            ['event_staffing_group' => 2, 'volunteer_person' => 3],
            ['event_staffing_group' => 4, 'volunteer_person' => 3],
        ]);
        DB::table('event_staffing_assignment')->insert([
            ['event_staffing_role' => 6, 'volunteer_person' => 4],
            ['event_staffing_role' => 6, 'volunteer_person' => 2],
        ]);
    }

    public function test_one_page_per_program_and_kind_with_sorted_names_and_without_cancelled(): void
    {
        $event = \App\Models\Event::find(1) ?? new \App\Models\Event(['id' => 1]);
        $event->id = 1;
        $document = app(StaffingListAssembler::class)->assemble($event);

        // Explore comes first (program order), referees have nobody and drop out, the empty reserve group too
        $this->assertSame(['Explore – Gutachter:innen', 'Challenge – Jury'], array_column($document['pages'], 'title'));
        $jury = $document['pages'][1]['columns'];
        $this->assertCount(2, $jury);
        $this->assertSame('Jury-Gruppe 1', $jury[0]['head']);
        $this->assertSame(['Zoe Adam', 'Anna Zander'], $jury[0]['names']);
        $this->assertSame(['Bea Berg'], $jury[1]['names']);

        // The jury lead stands on the jury page (Cem called off); the experts have no lead yet
        $this->assertSame([['label' => 'Jury-Verantwortliche:r', 'names' => ['Anna Zander']]], $document['pages'][1]['leaders']);
        $this->assertSame([['label' => 'Gutachter:innen-Verantwortliche:r', 'names' => []]], $document['pages'][0]['leaders']);
    }

    public function test_two_explore_groups_name_the_judge_groups_morning_and_afternoon(): void
    {
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'e1_teams', 'value' => '1'],
            ['id' => 2, 'name' => 'e2_teams', 'value' => '1'],
            ['id' => 3, 'name' => 'e1_lanes', 'value' => '1'],
        ]);
        DB::table('event_staffing_group')->insert(['id' => 6, 'event_staffing_role' => 3, 'group_index' => 2, 'surplus' => false]);
        DB::table('event_staffing_assignment')->insert(['event_staffing_group' => 6, 'volunteer_person' => 1]);
        DB::table('m_role')->insert(['id' => 38, 'name' => 'Gutachter:innen-Verantwortliche:r (Nachmittag)', 'first_program' => 2, 'sequence' => 11]);
        DB::table('event_staffing_role')->insert(['id' => 7, 'event' => 1, 'm_role' => 38, 'label' => 'Gutachter:innen-Verantwortliche:r (Nachmittag)', 'group_label' => null]);
        DB::table('event_staffing_assignment')->insert(['event_staffing_role' => 7, 'volunteer_person' => 1]);

        $event = new \App\Models\Event;
        $event->id = 1;
        $document = app(StaffingListAssembler::class)->assemble($event);

        $explore = $document['pages'][0]['columns'];
        $this->assertSame(['Gutachter:innen-Gruppe 1 (Vormittag)', 'Gutachter:innen-Gruppe 2 (Nachmittag)'], array_column($explore, 'head'));
        // Two leads for Explore: the morning one and the one for the afternoon
        $this->assertSame(
            [['label' => 'Gutachter:innen-Verantwortliche:r (Vormittag)', 'names' => []], ['label' => 'Gutachter:innen-Verantwortliche:r (Nachmittag)', 'names' => ['Zoe Adam']]],
            $document['pages'][0]['leaders'],
        );
        // The jury of the Challenge is not split
        $this->assertSame('Jury-Gruppe 1', $document['pages'][1]['columns'][0]['head']);
    }

    public function test_renders_a_pdf(): void
    {
        $event = new \App\Models\Event;
        $event->id = 1;
        $document = app(StaffingListAssembler::class)->assemble($event);
        $pdf = (new StaffingListTcpdfRenderer)->render($document, 'Personalliste');
        $this->assertTrue(str_starts_with($pdf, '%PDF'));

        $empty = (new StaffingListTcpdfRenderer)->render(['pages' => []], 'Personalliste');
        $this->assertTrue(str_starts_with($empty, '%PDF'));
    }
}
