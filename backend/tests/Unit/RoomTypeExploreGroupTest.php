<?php

namespace Tests\Unit;

use App\Services\PracticeTables;
use App\Services\RoomTypeFetcherService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class RoomTypeExploreGroupTest extends TestCase
{
    public function test_each_room_type_is_listed_once_with_its_explore_group(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Room type tests require sqlite.');
        }

        Schema::dropAllTables();
        $tables = [
            'm_room_type_group' => ['name', 'sequence'],
            'm_room_type' => ['name', 'sequence', 'room_type_group', 'first_program'],
            'activity_group' => ['plan', 'explore_group'],
            'activity' => ['activity_group', 'room_type', 'extra_block'],
            'extra_block' => ['name', 'first_program'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $column === 'name' ? $table->string($column) : $table->unsignedInteger($column)->nullable();
                }
            });
        }
        DB::table('m_room_type_group')->insert(['id' => 1, 'name' => 'FLL Explore', 'sequence' => 1]);
        foreach (['Begutachtung 1', 'Begutachtung 3', 'Eröffnung', 'Gemischt', 'Mit und ohne'] as $i => $name) {
            DB::table('m_room_type')->insert(['id' => $i + 1, 'name' => $name, 'sequence' => $i, 'room_type_group' => 1, 'first_program' => 2]);
        }
        DB::table('extra_block')->insert(['id' => 1, 'name' => 'Check-In', 'first_program' => 2]);
        DB::table('activity_group')->insert([
            ['id' => 1, 'plan' => 5, 'explore_group' => 1],
            ['id' => 2, 'plan' => 5, 'explore_group' => 2],
            ['id' => 3, 'plan' => 5, 'explore_group' => null],
            ['id' => 4, 'plan' => 6, 'explore_group' => 2],
        ]);
        $activity = fn (int $group, ?int $roomType, ?int $block = null) => DB::table('activity')
            ->insert(['activity_group' => $group, 'room_type' => $roomType, 'extra_block' => $block]);
        $activity(1, 1);
        $activity(1, 1);
        $activity(4, 1); // another plan
        $activity(2, 2);
        $activity(3, 3);
        $activity(1, 4);
        $activity(2, 4);
        $activity(1, 5);
        $activity(3, 5);
        $activity(3, null, 1);

        $tables = Mockery::mock(PracticeTables::class);
        $tables->shouldReceive('items')->andReturn(collect());
        $groups = (new RoomTypeFetcherService($tables))->fetchRoomTypes(5);

        $this->assertSame([
            ['Begutachtung 1', 1],
            ['Begutachtung 3', 2],
            ['Eröffnung', null],
            ['Gemischt', null],
            ['Mit und ohne', null],
            ['Check-In', null],
        ], array_map(
            fn (array $type) => [$type['type_name'], $type['explore_group']],
            array_merge(...array_column($groups, 'room_types')),
        ));
    }
}
