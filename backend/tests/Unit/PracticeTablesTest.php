<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\PlanRoomTypeController;
use App\Services\PracticeTables;
use App\Services\RoomTypeFetcherService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PracticeTablesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Practice table tests require sqlite.');
        }

        Schema::dropAllTables();
        $tables = [
            'event' => ['date'],
            'plan' => ['event'],
            'event_program' => ['event', 'first_program'],
            'm_parameter' => ['name', 'value', 'first_program'],
            'plan_param_value' => ['plan', 'parameter', 'set_value'],
            'm_room_type_group' => ['name', 'sequence'],
            'm_room_type' => ['code', 'name', 'sequence', 'room_type_group', 'first_program'],
            'room' => ['event', 'name', 'navigation_instruction', 'is_accessible'],
            'room_type_room' => ['room_type', 'room', 'event'],
            'activity_group' => ['plan', 'explore_group'],
            'activity' => ['activity_group', 'room_type', 'extra_block'],
            'extra_block' => ['plan', 'name', 'first_program', 'room', 'start'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $numeric = in_array($column, ['event', 'plan', 'first_program', 'parameter', 'sequence', 'room_type_group', 'room_type', 'room', 'activity_group', 'extra_block'], true);
                    $numeric ? $table->unsignedInteger($column)->nullable() : $table->string($column)->nullable();
                }
            });
        }

        DB::table('event')->insert(['id' => 1, 'date' => '2026-11-28']);
        DB::table('plan')->insert(['id' => 5, 'event' => 1]);
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'c_practice_tables', 'value' => '2', 'first_program' => 3],
            ['id' => 2, 'name' => 'f8_practice_mats', 'value' => '2', 'first_program' => 8],
        ]);
        DB::table('m_room_type_group')->insert([
            ['id' => 3, 'name' => 'FLL Challenge', 'sequence' => 13],
            ['id' => 11, 'name' => 'FLL Future 8+', 'sequence' => 4],
        ]);
        foreach (range(1, 8) as $number) {
            DB::table('m_room_type')->insert([
                ['id' => 100 + $number, 'code' => 'c_practice_table_'.$number, 'name' => 'Übungstisch '.$number, 'sequence' => 460 + $number, 'room_type_group' => 3, 'first_program' => 3],
                ['id' => 200 + $number, 'code' => 'f8_practice_mat_'.$number, 'name' => 'Übungsmatte '.$number, 'sequence' => 460 + $number, 'room_type_group' => 11, 'first_program' => 8],
            ]);
        }
        DB::table('room')->insert([
            ['id' => 1, 'event' => 1, 'name' => 'Mensa', 'navigation_instruction' => 'EG links', 'is_accessible' => 1],
            ['id' => 2, 'event' => 1, 'name' => 'Aula', 'navigation_instruction' => null, 'is_accessible' => 0],
        ]);
    }

    public function test_each_attached_program_has_its_own_and_explore_has_none(): void
    {
        $this->programs(2);
        $this->assertSame([], $this->names());
        $this->assertSame([], app(PracticeTables::class)->roomsByProgram(5));

        $this->programs(2, 3);
        $this->assertSame(['Übungstisch 1', 'Übungstisch 2'], $this->names());

        $this->programs(3, 8);
        $this->assertEqualsCanonicalizing(
            ['Übungstisch 1', 'Übungstisch 2', 'Übungsmatte 1', 'Übungsmatte 2'],
            $this->names(),
        );
    }

    public function test_the_parameter_of_the_plan_sets_the_number(): void
    {
        $this->programs(3);
        DB::table('plan_param_value')->insert([
            ['plan' => 5, 'parameter' => 1, 'set_value' => '4'],
            ['plan' => 6, 'parameter' => 1, 'set_value' => '8'],
        ]);

        $this->assertSame(['Übungstisch 1', 'Übungstisch 2', 'Übungstisch 3', 'Übungstisch 4'], $this->names());
    }

    public function test_without_the_master_data_there_are_none(): void
    {
        $this->programs(3, 8);
        DB::table('m_room_type')->where('first_program', 3)->delete();
        DB::table('m_parameter')->where('id', 2)->delete();

        $this->assertSame([], $this->names());
        $this->assertSame([], app(PracticeTables::class)->roomsByProgram(5));
    }

    public function test_the_page_lists_them_under_their_program(): void
    {
        $this->programs(3, 8);

        $groups = app(RoomTypeFetcherService::class)->fetchRoomTypes(5);

        $this->assertSame(['FLL Future 8+', 'FLL Challenge'], array_column($groups, 'name'));
        $this->assertSame(
            ['type_id' => 101, 'type_name' => 'Übungstisch 1', 'first_program' => 3, 'item_type' => 'room_type', 'explore_group' => null],
            $groups[1]['room_types'][0],
        );
    }

    public function test_one_without_a_room_counts_as_unmapped(): void
    {
        $this->programs(3);
        $this->assign(101, 1);
        $unmapped = fn () => app(PlanRoomTypeController::class)->unmappedRoomTypes(5)->getData(true);

        $this->assertSame(['Übungstisch 2'], array_column($unmapped()[0]['room_types'], 'type_name'));

        $this->assign(102, 1);
        $this->assertSame([], $unmapped());
    }

    public function test_rooms_are_named_once_per_program(): void
    {
        $this->programs(3, 8);
        DB::table('plan_param_value')->insert(['plan' => 5, 'parameter' => 1, 'set_value' => '3']);
        $this->assign(101, 1);
        $this->assign(102, 1);
        $this->assign(103, 2);
        $this->assign(104, 2);
        $this->assign(201, 1);

        $rooms = app(PracticeTables::class)->roomsByProgram(5);

        $this->assertSame([3, 8], array_keys($rooms));
        $this->assertSame('Übungstische', $rooms[3]['label']);
        $this->assertSame(['Aula', 'Mensa'], array_map(fn ($room) => $room->name, $rooms[3]['rooms']));
        $this->assertSame('EG links', $rooms[3]['rooms'][1]->navigation);
        $this->assertSame('Übungsmatten', $rooms[8]['label']);
        $this->assertSame([null, 'Mensa'], array_map(fn ($room) => $room?->name, $rooms[8]['rooms']));
    }

    public function test_tables_beyond_the_number_do_not_count(): void
    {
        $this->programs(3);
        $this->assign(101, 1);
        $this->assign(102, 1);
        $this->assign(103, 2);

        $rooms = app(PracticeTables::class)->roomsByProgram(5);

        $this->assertSame(['Mensa'], array_map(fn ($room) => $room->name, $rooms[3]['rooms']));
    }

    private function programs(int ...$ids): void
    {
        DB::table('event_program')->delete();
        DB::table('event_program')->insert(array_map(fn (int $id) => ['event' => 1, 'first_program' => $id], $ids));
    }

    private function assign(int $roomType, int $room): void
    {
        DB::table('room_type_room')->insert(['room_type' => $roomType, 'room' => $room, 'event' => 1]);
    }

    /** @return list<string> */
    private function names(): array
    {
        return app(PracticeTables::class)->items(5)->pluck('type_name')->all();
    }
}
