<?php

namespace Tests\Unit;

use App\Models\Event;
use App\Models\EventProgram;
use App\Support\PublicSchedulePayload;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicSchedulePayloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    public function test_builds_team_lanes_from_draht_programs(): void
    {
        $event = new Event([
            'id' => 42,
            'date' => '2026-03-15',
            'days' => 1,
            'enddate' => null,
        ]);
        $event->setRelation('programs', collect([
            new EventProgram(['first_program' => 1]),
            new EventProgram(['first_program' => 2]),
        ]));

        Schema::getConnection()->table('m_first_program')->insert([
            [
                'id' => 1,
                'name' => 'EXPLORE',
                'display_name' => 'Explore',
                'sequence' => 1,
                'color_hex' => '00A651',
            ],
            [
                'id' => 2,
                'name' => 'CHALLENGE',
                'display_name' => 'Challenge',
                'sequence' => 2,
                'color_hex' => 'ED1C24',
            ],
        ]);

        $payload = PublicSchedulePayload::from($event, [
            'address' => 'Musterstraße 1',
            'contact' => [],
            'programs' => [
                [
                    'first_program' => 1,
                    'name' => 'EXPLORE',
                    'teams' => [
                        ['ref' => '1234', 'name' => 'Robo Kids', 'organization' => 'Schule A', 'location' => 'Köln'],
                    ],
                    'capacity' => 8,
                ],
                [
                    'first_program' => 2,
                    'name' => 'CHALLENGE',
                    'teams' => [
                        ['ref' => '5678', 'name' => 'Brick Bots'],
                    ],
                ],
            ],
        ], 1);

        $this->assertSame([
            [
                'program_id' => 1,
                'name' => 'Explore',
                'official_name' => 'Explore',
                'sequence' => 1,
                'color_hex' => '00A651',
                'capacity' => 8,
                'teams' => [
                    ['ref' => '1234', 'name' => 'Robo Kids', 'organization' => 'Schule A', 'location' => 'Köln'],
                ],
            ],
            [
                'program_id' => 2,
                'name' => 'Challenge',
                'official_name' => 'Challenge',
                'sequence' => 2,
                'color_hex' => 'ED1C24',
                'capacity' => 0,
                'teams' => [
                    ['ref' => '5678', 'name' => 'Brick Bots', 'organization' => null, 'location' => null],
                ],
            ],
        ], $payload['teams']['lanes']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('levelsAndGroups')]
    public function test_explore_teams_carry_their_half_day_from_level_three(int $level, bool $twoGroups, bool $expected): void
    {
        foreach (['plan', 'team', 'team_plan', 'm_parameter', 'plan_param_value'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('plan', fn (Blueprint $t) => [$t->id(), $t->unsignedInteger('event')]);
        Schema::create('team', fn (Blueprint $t) => [$t->id(), $t->unsignedInteger('event'), $t->unsignedInteger('first_program'), $t->string('team_number_hot')->nullable()]);
        Schema::create('team_plan', fn (Blueprint $t) => [$t->id(), $t->unsignedInteger('plan'), $t->unsignedInteger('team'), $t->unsignedInteger('team_number_plan')]);
        Schema::create('m_parameter', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('value')->nullable()]);
        Schema::create('plan_param_value', fn (Blueprint $t) => [$t->id(), $t->unsignedInteger('plan'), $t->unsignedInteger('parameter'), $t->string('set_value')->nullable()]);

        $db = Schema::getConnection();
        $db->table('m_first_program')->insert(['id' => 2, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1, 'color_hex' => '00A651']);
        $db->table('plan')->insert(['id' => 1, 'event' => 44]);
        $db->table('m_parameter')->insert([['id' => 1, 'name' => 'e1_teams', 'value' => '0'], ['id' => 2, 'name' => 'e2_teams', 'value' => '0']]);
        $db->table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 1, 'set_value' => '2'],
            ['plan' => 1, 'parameter' => 2, 'set_value' => $twoGroups ? '1' : '0'],
        ]);
        foreach ([1 => '1001', 2 => '1002', 3 => '1003'] as $number => $ref) {
            $db->table('team')->insert(['id' => $number, 'event' => 44, 'first_program' => 2, 'team_number_hot' => $ref]);
            $db->table('team_plan')->insert(['plan' => 1, 'team' => $number, 'team_number_plan' => $number]);
        }

        $event = new Event(['id' => 44, 'date' => '2026-03-15', 'days' => 1, 'enddate' => null]);
        $event->setRelation('programs', collect([new EventProgram(['first_program' => 2])]));
        $payload = PublicSchedulePayload::from($event, ['programs' => [[
            'first_program' => 2,
            'name' => 'EXPLORE',
            'teams' => [['ref' => '1001', 'name' => 'A'], ['ref' => '1002', 'name' => 'B'], ['ref' => '1003', 'name' => 'C'], ['ref' => '9999', 'name' => 'Unbekannt']],
        ]]], $level);

        $groups = array_column($payload['teams']['lanes'][0]['teams'], 'group', 'ref');
        if ($expected) {
            $this->assertSame(['1001' => 'Vormittag', '1002' => 'Vormittag', '1003' => 'Nachmittag'], $groups);
        } else {
            $this->assertSame([], $groups);
        }
    }

    /** @return array<string, array{int, bool, bool}> */
    public static function levelsAndGroups(): array
    {
        return [
            'level 4, two groups' => [4, true, true],
            'level 3, two groups' => [3, true, true],
            'level 2, two groups' => [2, true, false],
            'level 4, one group' => [4, false, false],
        ];
    }

    public function test_omits_programs_without_teams(): void
    {
        $event = new Event([
            'id' => 43,
            'date' => '2026-03-15',
            'days' => 1,
            'enddate' => null,
        ]);
        $event->setRelation('programs', collect([
            new EventProgram(['first_program' => 1]),
            new EventProgram(['first_program' => 8]),
        ]));

        Schema::getConnection()->table('m_first_program')->insert([
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1, 'color_hex' => '00A651'],
            ['id' => 8, 'name' => 'FUTURE_8', 'display_name' => 'Future 8+', 'sequence' => 3, 'color_hex' => '111111'],
        ]);

        $payload = PublicSchedulePayload::from($event, [
            'programs' => [
                [
                    'first_program' => 1,
                    'teams' => [['ref' => '42', 'name' => 'Only Explore']],
                ],
                [
                    'first_program' => 8,
                    'teams' => [],
                ],
            ],
        ], 1);

        $this->assertCount(1, $payload['teams']['lanes']);
        $this->assertSame('Explore', $payload['teams']['lanes'][0]['name']);
        $this->assertSame(0, $payload['teams']['lanes'][0]['capacity']);
        $this->assertSame(
            [['ref' => '42', 'name' => 'Only Explore', 'organization' => null, 'location' => null]],
            $payload['teams']['lanes'][0]['teams']
        );
    }

    public function test_lists_qualifying_spots_per_program(): void
    {
        $event = new Event([
            'id' => 44,
            'date' => '2026-02-20',
            'days' => 1,
            'enddate' => null,
        ]);
        $event->setRelation('programs', collect([
            new EventProgram(['first_program' => 1]),
            new EventProgram(['first_program' => 2]),
        ]));

        Schema::getConnection()->table('m_first_program')->insert([
            ['id' => 1, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1, 'color_hex' => '00A651'],
            ['id' => 2, 'name' => 'CHALLENGE', 'display_name' => 'Challenge', 'sequence' => 2, 'color_hex' => 'ED1C24'],
        ]);

        $payload = PublicSchedulePayload::from($event, [
            'programs' => [
                [
                    'first_program' => 1,
                    'teams' => [],
                    'scheduledata' => ['quali_spots' => 0, 'qualifies_to' => null],
                ],
                [
                    'first_program' => 2,
                    'teams' => [],
                    'scheduledata' => [
                        'quali_spots' => '2',
                        'qualifies_to' => ['id' => 7, 'name' => 'Qualifikation Deutschland - Aachen', 'name_en' => ''],
                    ],
                ],
            ],
        ], 1);

        $this->assertSame([
            [
                'program_id' => 2,
                'name' => 'Challenge',
                'color_hex' => 'ED1C24',
                'spots' => 2,
                'qualifies_to' => ['name' => 'Qualifikation Deutschland - Aachen', 'name_en' => null],
            ],
        ], $payload['qualification']);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('m_first_program');
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->integer('sequence');
            $table->string('color_hex')->nullable();
        });
    }
}
