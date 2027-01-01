<?php

namespace Tests\Unit;

use App\Print\RoomSheetAssembler;
use App\Services\ActivityFetcherService;
use App\Services\EventTitleService;
use App\Services\PracticeTables;
use App\Support\ExploreGroupColor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class RoomSheetAssemblerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('RoomSheetAssembler tests require sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->unsignedInteger('level')->nullable();
        });
        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->string('official_name')->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->string('logo_stem')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
        });
        Schema::create('room', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->string('name');
            $table->unsignedInteger('sequence')->nullable();
        });
        Schema::create('team', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event')->nullable();
            $table->string('name')->nullable();
            $table->unsignedInteger('team_number_hot')->nullable();
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('team_plan', function (Blueprint $table) {
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team');
            $table->unsignedInteger('team_number_plan')->nullable();
            $table->unsignedInteger('room')->nullable();
            $table->boolean('noshow')->default(false);
        });
        Schema::create('m_visibility', function (Blueprint $table) {
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('role');
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_returns_null_when_plan_missing(): void
    {
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->never();

        $this->assertNull((new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(9));
    }

    public function test_team_only_room_has_columns_and_no_activities(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Aula', 1);
        $this->insertTeam(1, 3, 'Alpha', 1, 10, 1);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect());

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertNotNull($document);
        $this->assertFalse($document['show_program_logos']);
        $this->assertCount(1, $document['sections']);
        $this->assertSame('Aula', $document['sections'][0]['subject']);
        $this->assertSame('F78B1F', $document['sections'][0]['color_hex']);
        $this->assertSame([], $document['sections'][0]['activities']);
        $this->assertCount(1, $document['sections'][0]['team_columns']);
        $this->assertSame('Challenge', $document['sections'][0]['team_columns'][0]['display_name']);
        $this->assertSame('Challenge', $document['sections'][0]['team_columns'][0]['official_name']);
        $this->assertSame('Alpha (0001)', $document['sections'][0]['team_columns'][0]['teams'][0]['label']);
    }

    public function test_a_room_with_practice_tables_only_gets_a_sheet(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Aula', 1);
        $this->insertRoom(11, 'Mensa', 2);
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect());
        $practice = $this->practice([3 => ['label' => 'Übungstische', 'rooms' => [null, (object) ['id' => 11, 'name' => 'Mensa']]]]);

        $sections = (new RoomSheetAssembler($fetcher, new EventTitleService, $practice))->assemble(1)['sections'];

        $this->assertSame(['Mensa'], array_column($sections, 'subject'));
        $this->assertSame([['all_day' => true, 'program_id' => 3, 'action' => 'Übungstische']], $sections[0]['activities']);
    }

    public function test_team_columns_pass_catalog_official_name_html(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2, '<i>FIRST</i> LEGO League Challenge');
        $this->insertRoom(10, 'Aula', 1);
        $this->insertTeam(1, 3, 'Alpha', 1, 10, 1);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect());

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertSame(
            '<i>FIRST</i> LEGO League Challenge',
            $document['sections'][0]['team_columns'][0]['official_name']
        );
    }

    public function test_activity_only_room_omits_team_columns(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(1, 10, '09:00:00', '09:15:00', 'Eröffnung', 'g_opening', 3),
        ]));

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertArrayNotHasKey('team_columns', $document['sections'][0]);
        $this->assertCount(1, $document['sections'][0]['activities']);
        $this->assertSame('09:00', $document['sections'][0]['activities'][0]['start']);
        $this->assertSame('Eröffnung', $document['sections'][0]['activities'][0]['action']);
        $this->assertTrue($document['sections'][0]['activities'][0]['private']);
    }

    public function test_two_programs_make_logo_column_and_empty_explore_column(): void
    {
        $this->seedEvent();
        $this->attachProgram(2, 'EXPLORE', 'Explore', 1);
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Aula', 1);
        $this->insertTeam(1, 3, 'Alpha', 1, 10, 1);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect());

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertTrue($document['show_program_logos']);
        $columns = $document['sections'][0]['team_columns'];
        $this->assertCount(2, $columns);
        $this->assertSame(2, $columns[0]['program_id']);
        $this->assertSame([], $columns[0]['teams']);
        $this->assertSame(3, $columns[1]['program_id']);
        $this->assertSame('Alpha (0001)', $columns[1]['teams'][0]['label']);
    }

    public function test_empty_room_is_omitted_and_order_follows_sequence(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(1, 'Empty', 1);
        $this->insertRoom(2, 'Second', 3);
        $this->insertRoom(3, 'First', 2);
        $this->insertTeam(1, 3, 'Alpha', 1, 3, 1);
        $this->insertTeam(2, 3, 'Beta', 2, 2, 2);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect());

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertSame(['First', 'Second'], array_column($document['sections'], 'subject'));
    }

    public function test_slot_activity_uses_team_plan_name(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);
        $this->insertTeam(1, 3, 'Alpha', 4, 10, 2);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(5, 10, '11:00:00', '11:10:00', 'Slot', 'c_slot_block', 3, 2),
        ]));

        $document = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1);

        $this->assertSame(
            'Slot, Alpha (0004)',
            $document['sections'][0]['activities'][0]['action']
        );
        $this->assertTrue($document['sections'][0]['activities'][0]['private']);
    }

    public function test_slot_team_without_a_room_is_named(): void
    {
        $this->seedSlotTeams();

        $this->assertSame('Slot, Alpha (0004)', $this->slotAction('c_slot_block', 3, 2));
    }

    public function test_slot_never_names_a_team_of_another_program(): void
    {
        $this->seedSlotTeams();

        $this->assertSame('Slot, T05 (Noch nicht angemeldet)', $this->slotAction('c_slot_block', 3, 5));
    }

    public function test_slot_without_a_program_names_the_team_only_when_it_is_certain(): void
    {
        $this->seedSlotTeams();

        $this->assertSame('Slot, Gamma (0006)', $this->slotAction('g_slot_block', 0, 5));
        $this->assertSame('Slot, T02', $this->slotAction('g_slot_block', 0, 2));
    }

    public function test_a_team_without_a_room_is_in_no_team_list(): void
    {
        $this->seedSlotTeams();
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->andReturn(collect());

        $sections = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'];

        $this->assertCount(1, $sections);
        $this->assertStringNotContainsString('Alpha', json_encode($sections));
        $this->assertStringContainsString('Beta', json_encode($sections));
    }

    public function test_publikum_visibility_on_any_audience_role_is_public(): void
    {
        $this->seedEvent();
        $this->attachProgram(2, 'EXPLORE', 'Explore', 1);
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);
        $this->grantAudience(40, 6);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(1, 10, '09:00:00', '09:15:00', 'Eröffnung', 'g_opening', 3, atdId: 40),
        ]));

        $row = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0]['activities'][0];

        $this->assertSame('Eröffnung', $row['action']);
        $this->assertFalse($row['private']);
    }

    public function test_joint_publikum_visibility_is_public(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);
        $this->grantAudience(41, 14);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(1, 10, '09:00:00', '09:15:00', 'Eröffnung', 'g_opening', 3, atdId: 41),
        ]));

        $this->assertFalse(
            (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0]['activities'][0]['private']
        );
    }

    public function test_future_publikum_visibility_is_public(): void
    {
        $this->seedEvent();
        $this->attachProgram(8, 'FUTURE', 'Future', 3);
        $this->insertRoom(10, 'Halle', 1);
        $this->grantAudience(42, 24);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(1, 10, '09:00:00', '09:15:00', 'Allianz', 'f8_r_alliance', 8, atdId: 42),
        ]));

        $this->assertFalse(
            (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0]['activities'][0]['private']
        );
    }

    public function test_non_audience_visibility_stays_private_and_keeps_action(): void
    {
        $this->seedEvent();
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);
        $this->grantAudience(43, 5);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(1, 10, '09:00:00', '09:15:00', 'Briefing', 'c_briefing', 3, atdId: 43),
        ]));

        $row = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0]['activities'][0];

        $this->assertSame('Briefing', $row['action']);
        $this->assertTrue($row['private']);
    }

    public function test_two_explore_groups_in_one_room_are_split_and_coloured(): void
    {
        $this->seedEvent();
        $this->setExploreParams(1, 2, 1);
        $this->attachProgram(2, 'EXPLORE', 'Explore', 1);
        $this->insertRoom(10, 'Aula', 1);
        $this->insertTeam(1, 2, 'Alpha', 1, 10, 1);
        $this->insertTeam(2, 2, 'Beta', 2, 10, 2);
        $this->insertTeam(3, 2, 'Gamma', 3, 10, 3);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->inGroup($this->activity(1, 10, '10:30:00', '10:45:00', 'Begutachtung', 'e_briefing_judge', 2), 1),
            $this->inGroup($this->activity(2, 10, '15:30:00', '15:45:00', 'Begutachtung', 'e_briefing_judge', 2), 2),
            $this->inGroup($this->activity(3, 10, '15:00:00', '15:15:00', 'Eröffnung Explore (Nachmittag)', 'e2_opening', 2), 2),
        ]));

        $section = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0];

        $teams = $section['team_columns'][0]['teams'];
        $this->assertSame('Vormittag', $teams[0]['heading']);
        $this->assertSame(ExploreGroupColor::MORNING, $teams[0]['color']);
        $this->assertSame('Alpha (0001)', $teams[1]['label']);
        $this->assertSame(ExploreGroupColor::MORNING, $teams[1]['color']);
        $this->assertSame('Nachmittag', $teams[2]['heading']);
        $this->assertSame(['Beta (0002)', 'Gamma (0003)'], [$teams[3]['label'], $teams[4]['label']]);
        $this->assertSame(ExploreGroupColor::AFTERNOON, $teams[4]['color']);

        $actions = array_column($section['activities'], 'action');
        $this->assertSame(['Begutachtung (Vormittag)', 'Eröffnung Explore (Nachmittag)', 'Begutachtung (Nachmittag)'], $actions);
        $this->assertSame([ExploreGroupColor::MORNING, ExploreGroupColor::AFTERNOON, ExploreGroupColor::AFTERNOON], array_column($section['activities'], 'group_color'));
    }

    public function test_one_explore_group_changes_nothing(): void
    {
        $this->seedEvent();
        $this->setExploreParams(3, 0, 1);
        $this->attachProgram(2, 'EXPLORE', 'Explore', 1);
        $this->insertRoom(10, 'Aula', 1);
        $this->insertTeam(1, 2, 'Alpha', 1, 10, 1);

        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->inGroup($this->activity(1, 10, '10:30:00', '10:45:00', 'Begutachtung', 'e_briefing_judge', 2), 1),
        ]));

        $section = (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0];

        $this->assertSame([['color' => null, 'label' => 'Alpha (0001)', 'noshow' => false]], $section['team_columns'][0]['teams']);
        $this->assertSame('Begutachtung', $section['activities'][0]['action']);
        $this->assertNull($section['activities'][0]['group_color']);
    }

    private function inGroup(object $activity, int $group): object
    {
        $activity->group_explore_group = $group;

        return $activity;
    }

    private function setExploreParams(int $firstTeams, int $secondTeams, int $firstLanes): void
    {
        Schema::create('m_parameter', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('value')->nullable();
        });
        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });
        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'e1_teams', 'value' => (string) $firstTeams],
            ['id' => 2, 'name' => 'e2_teams', 'value' => (string) $secondTeams],
            ['id' => 3, 'name' => 'e1_lanes', 'value' => (string) $firstLanes],
        ]);
    }

    private function seedEvent(): void
    {
        DB::table('event')->insert(['id' => 1, 'name' => 'Leipzig', 'level' => 1]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
    }

    private function attachProgram(int $id, string $name, string $display, int $sequence, ?string $official = null): void
    {
        DB::table('m_first_program')->insert([
            'id' => $id,
            'name' => $name,
            'display_name' => $display,
            'official_name' => $official,
            'sequence' => $sequence,
            'logo_stem' => 'fll_'.strtolower($display),
        ]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => $id]);
    }

    /** Challenge 2 has no room; Explore 2 and 5 have one. */
    private function seedSlotTeams(): void
    {
        $this->seedEvent();
        $this->attachProgram(2, 'EXPLORE', 'Explore', 1);
        $this->attachProgram(3, 'CHALLENGE', 'Challenge', 2);
        $this->insertRoom(10, 'Halle', 1);
        $this->insertTeam(1, 3, 'Alpha', 4, null, 2);
        $this->insertTeam(2, 2, 'Beta', 5, 10, 2);
        $this->insertTeam(3, 2, 'Gamma', 6, 10, 5);
    }

    private function slotAction(string $code, int $program, int $slotTeam): string
    {
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->activity(5, 10, '11:00:00', '11:10:00', 'Slot', $code, $program, $slotTeam),
        ]));

        return (new RoomSheetAssembler($fetcher, new EventTitleService, $this->practice()))->assemble(1)['sections'][0]['activities'][0]['action'];
    }

    private function insertRoom(int $id, string $name, int $sequence): void
    {
        DB::table('room')->insert([
            'id' => $id,
            'event' => 1,
            'name' => $name,
            'sequence' => $sequence,
        ]);
    }

    private function insertTeam(int $id, int $program, string $name, int $hot, ?int $room, int $number): void
    {
        DB::table('team')->insert([
            'id' => $id,
            'event' => 1,
            'name' => $name,
            'team_number_hot' => $hot,
            'first_program' => $program,
        ]);
        DB::table('team_plan')->insert([
            'plan' => 1,
            'team' => $id,
            'team_number_plan' => $number,
            'room' => $room,
            'noshow' => 0,
        ]);
    }

    private function grantAudience(int $atdId, int $roleId): void
    {
        DB::table('m_visibility')->insert([
            'activity_type_detail' => $atdId,
            'role' => $roleId,
        ]);
    }

    private function activity(
        int $id,
        int $roomId,
        string $start,
        string $end,
        string $name,
        string $code,
        int $program,
        ?int $slotTeam = null,
        int $atdId = 0,
    ): object {
        return (object) [
            'activity_id' => $id,
            'room_id' => $roomId,
            'start_time' => $start,
            'end_time' => $end,
            'activity_name' => $name,
            'activity_atd_name' => $name,
            'activity_type_code' => $code,
            'activity_first_program_id' => $program,
            'activity_type_detail_id' => $atdId > 0 ? $atdId : $id,
            'slot_team' => $slotTeam,
        ];
    }

    /** @param array<int, array{label: string, rooms: list<object|null>}> $rooms */
    private function practice(array $rooms = []): PracticeTables
    {
        $practice = Mockery::mock(PracticeTables::class);
        $practice->shouldReceive('roomsByProgram')->andReturn($rooms);

        return $practice;
    }
}
