<?php

namespace Tests\Unit\Export;

use App\Export\Rooms\RoomUsageSpreadsheetSource;
use App\Models\Event;
use App\Services\ActivityFetcherService;
use App\Services\EventTitleService;
use App\Services\PracticeTables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RoomUsageSpreadsheetSourceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Room usage tests require sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->string('display_name');
            $table->unsignedInteger('sequence');
        });
        Schema::create('room', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->string('name');
            $table->unsignedInteger('sequence');
        });
        Schema::create('team', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->string('name');
        });
        Schema::create('team_plan', function (Blueprint $table) {
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team');
            $table->unsignedInteger('room')->nullable();
        });

        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('m_first_program')->insert([
            ['id' => 2, 'display_name' => 'Explore', 'sequence' => 1],
            ['id' => 3, 'display_name' => 'Challenge', 'sequence' => 2],
        ]);
        DB::table('room')->insert([
            ['id' => 1, 'event' => 1, 'name' => 'Aula', 'sequence' => 2],
            ['id' => 2, 'event' => 1, 'name' => 'Mensa', 'sequence' => 1],
            ['id' => 9, 'event' => 2, 'name' => 'Fremd', 'sequence' => 1],
        ]);
        $this->mock(EventTitleService::class)->shouldReceive('getEventTitleLong')->andReturn('Probe');
        $this->practice([]);
    }

    public function test_one_row_per_group_and_room_with_the_time_in_that_room(): void
    {
        $this->activities([
            $this->activity(10, 1, '09:00', '09:30', 'Jurybewertung', 3),
            $this->activity(10, 1, '09:30', '09:35', 'Jurybewertung', 3),
            $this->activity(10, 2, '09:10', '09:50', 'Jurybewertung', 3),
            $this->activity(11, 1, '10:00', '10:35', 'Jurybewertung', 3),
            $this->activity(12, 1, '08:00', '08:20', 'Eröffnung', 0),
            $this->activity(13, 1, '10:00', '10:20', 'Spielrunde', 2),
            $this->activity(14, 1, '10:00', '10:35', 'Beratung', 3),
        ]);

        $this->assertSame([
            ['2026-11-28', 'Aula', '08:00', '08:20', 20, 'Übergreifend', 'Eröffnung'],
            ['2026-11-28', 'Aula', '09:00', '09:35', 35, 'Challenge', 'Jurybewertung'],
            ['2026-11-28', 'Aula', '10:00', '10:20', 20, 'Explore', 'Spielrunde'],
            ['2026-11-28', 'Aula', '10:00', '10:35', 35, 'Challenge', 'Beratung'],
            ['2026-11-28', 'Aula', '10:00', '10:35', 35, 'Challenge', 'Jurybewertung'],
            ['2026-11-28', 'Mensa', '09:10', '09:50', 40, 'Challenge', 'Jurybewertung'],
        ], $this->rows());
    }

    public function test_the_columns_start_with_the_room_and_its_time(): void
    {
        $this->activities([]);
        $event = (new Event)->forceFill(['id' => 1, 'date' => '2026-11-28', 'days' => 1]);

        $this->assertSame(
            ['Tag', 'Raum', 'Beginn', 'Ende', 'Dauer (Minuten)', 'Programm', 'Aktivität'],
            array_column((new RoomUsageSpreadsheetSource($event, []))->document()->sheets[0]->columns, 'label'),
        );
    }

    public function test_team_rooms_come_first_and_name_missing_numbers(): void
    {
        $this->activities([$this->activity(10, 1, '08:00', '08:20', 'Coaches-Briefing', 3)]);
        $this->team(1, 3, 'Beta', 1);
        $this->team(2, 3, 'Alpha', 1);
        $this->team(3, 2, 'Lotus', 1);
        $this->team(4, 3, 'Gamma', 2);

        $this->assertSame([
            ['2026-11-28', 'Aula', null, null, 'ganzer Tag', 'Challenge', 'Teamraum: Alpha, Beta (18)'],
            ['2026-11-28', 'Aula', null, null, 'ganzer Tag', 'Explore', 'Teamraum: Lotus (7)'],
            ['2026-11-28', 'Aula', '08:00', '08:20', 20, 'Challenge', 'Coaches-Briefing'],
            ['2026-11-28', 'Mensa', null, null, 'ganzer Tag', 'Challenge', 'Teamraum: Gamma'],
        ], $this->rows([1 => 10, 2 => 8, 3 => 7]));

        $this->assertSame('Teamraum: Alpha, Beta (mind. 10)', $this->rows([1 => 10, 2 => null])[0][6]);
        $this->assertSame('Teamraum: Alpha, Beta', $this->rows([])[0][6]);
    }

    public function test_what_has_no_room_comes_last_and_empty_rooms_stay(): void
    {
        $end = $this->activity(11, null, '16:50', '16:50', 'Ende der Veranstaltung ca.', null);
        $end->room_type_id = null;
        $block = $this->activity(10, null, '08:00', '08:20', 'Mittagessen', null);
        $block->room_type_id = null;
        $block->extra_block_id = 40;
        $this->activities([$block, $end]);
        $this->team(1, 3, 'Alpha', null);

        $this->assertSame([
            ['2026-11-28', 'Aula', null, null, null, null, null],
            ['2026-11-28', 'Mensa', null, null, null, null, null],
            ['2026-11-28', 'ohne Raum', null, null, 'ganzer Tag', 'Challenge', 'Teamraum: Alpha'],
            ['2026-11-28', 'ohne Raum', '08:00', '08:20', 20, 'Übergreifend', 'Mittagessen'],
        ], $this->rows());
    }

    public function test_every_day_is_complete(): void
    {
        $this->activities([
            $this->activity(10, 1, '08:00', '08:20', 'Check-In', 3),
            $this->activity(11, 2, '09:00', '09:30', 'Finale', 3, '2026-11-29'),
        ]);
        $this->team(1, 3, 'Alpha', 1);

        $rows = array_map(fn (array $row) => implode('|', [$row[0], $row[1], $row[5], $row[6]]), $this->rows(days: 2));

        $this->assertSame([
            '2026-11-28|Aula|Challenge|Teamraum: Alpha',
            '2026-11-28|Aula|Challenge|Check-In',
            '2026-11-28|Mensa||',
            '2026-11-29|Aula|Challenge|Teamraum: Alpha',
            '2026-11-29|Mensa|Challenge|Finale',
        ], $rows);
    }

    public function test_activities_have_the_names_of_the_page(): void
    {
        $rows = [
            $this->activity(10, 1, '09:00', '09:30', 'Jury 1', 3),
            $this->activity(10, 1, '09:10', '09:40', 'Jury 2', 3),
            $this->activity(11, 1, '10:00', '10:30', 'Spielbereich', 3),
            $this->activity(12, 1, '11:00', '11:30', 'Spielbereich', 3),
        ];
        foreach (['Jurybewertung', 'Jurybewertung', 'Spielrunde 1', 'Spielrunde 2'] as $index => $group) {
            $rows[$index]->group_atd_name = $group;
        }
        $this->activities($rows);

        $this->assertSame(
            ['Jury 1', 'Jury 2', 'Spielbereich (Spielrunde 1)', 'Spielbereich (Spielrunde 2)', null],
            array_column($this->rows(), 6),
        );
    }

    public function test_an_own_block_before_the_event_is_listed_on_its_day(): void
    {
        $block = $this->activity(10, 1, '18:00', '19:00', 'Aufbau', null, '2026-11-27');
        $block->room_type_id = null;
        $block->extra_block_id = 40;
        $this->activities([$block]);
        $this->team(1, 3, 'Alpha', 1);

        $this->assertSame([
            '2026-11-27|Aula|Aufbau',
            '2026-11-28|Aula|Teamraum: Alpha',
            '2026-11-28|Mensa|',
        ], array_map(fn (array $row) => "$row[0]|$row[1]|$row[6]", $this->rows()));
    }

    public function test_rooms_are_sorted_by_name_not_as_on_the_page(): void
    {
        $this->activities([]);
        foreach (['A10', 'Übungsraum', 'a2', 'Werkstatt'] as $index => $name) {
            DB::table('room')->insert(['event' => 1, 'name' => $name, 'sequence' => 10 - $index]);
        }

        $this->assertSame(['a2', 'A10', 'Aula', 'Mensa', 'Übungsraum', 'Werkstatt'], array_column($this->rows(), 1));
    }

    public function test_without_a_plan_it_lists_rooms_and_teams(): void
    {
        DB::table('plan')->delete();
        $this->mock(ActivityFetcherService::class)->shouldNotReceive('fetchActivities');
        $this->team(1, 3, 'Alpha', null);

        $this->assertSame(['Aula', 'Mensa', 'ohne Raum'], array_column($this->rows(), 1));
    }

    public function test_the_overview_has_the_rows_of_the_excel_with_times_and_team_names(): void
    {
        $this->activities([
            $this->activity(10, 1, '09:00', '09:30', 'Jury 1', 3),
            $this->activity(10, 1, '09:30', '09:35', 'Jury 1', 3),
            $this->activity(12, 1, '08:00', '08:20', 'Coaches-Briefing', 3),
            $this->activity(13, null, '08:00', '08:20', 'Ohne Raum', 3),
        ]);
        $this->team(1, 3, 'Beta', 1);
        $this->team(2, 3, 'Alpha', 1);
        $this->team(3, 3, 'Gamma', null);

        $this->assertSame(
            ['2026-11-28' => [['room' => 'Aula', 'rows' => [
                ['time' => 'ganzer Tag', 'program' => 'Challenge', 'activity' => 'Teamraum: Alpha, Beta'],
                ['time' => '08:00–08:20', 'program' => 'Challenge', 'activity' => 'Coaches-Briefing'],
                ['time' => '09:00–09:35', 'program' => 'Challenge', 'activity' => 'Jury 1'],
            ]]]],
            $this->overview(),
        );
    }

    public function test_the_overview_lists_every_day_separately(): void
    {
        $this->activities([
            $this->activity(10, 1, '08:00', '08:20', 'Check-In', 3),
            $this->activity(11, 2, '09:00', '09:30', 'Finale', 3, '2026-11-29'),
        ]);

        $this->assertSame([
            '2026-11-28' => [['room' => 'Aula', 'rows' => [['time' => '08:00–08:20', 'program' => 'Challenge', 'activity' => 'Check-In']]]],
            '2026-11-29' => [['room' => 'Mensa', 'rows' => [['time' => '09:00–09:30', 'program' => 'Challenge', 'activity' => 'Finale']]]],
        ], $this->overview(2));
    }

    public function test_practice_tables_are_there_all_day_right_after_the_team_rooms(): void
    {
        $this->activities([$this->activity(10, 1, '08:00', '08:20', 'Check-In', 3)]);
        $this->team(1, 3, 'Alpha', 1);
        $this->practice([3 => ['label' => 'Übungstische', 'rooms' => [null, (object) ['id' => 1], (object) ['id' => 2]]]]);

        $rows = $this->rows(days: 2);

        $table = [null, null, 'ganzer Tag', 'Challenge', 'Übungstische'];
        $this->assertSame(['2026-11-28', 'Aula', null, null, 'ganzer Tag', 'Challenge', 'Teamraum: Alpha'], $rows[0]);
        $this->assertSame(['2026-11-28', 'Aula', ...$table], $rows[1]);
        $this->assertSame('Check-In', $rows[2][6]);
        $this->assertSame(['2026-11-28', 'Mensa', ...$table], $rows[3]);
        $this->assertSame(['2026-11-28', 'ohne Raum', ...$table], $rows[4]);
        $this->assertSame(
            [['Aula', 'Teamraum: Alpha'], ['Aula', 'Übungstische'], ['Mensa', 'Übungstische'], ['ohne Raum', 'Übungstische']],
            array_map(fn (array $row) => [$row[1], $row[6]], array_slice($rows, 5)),
        );
        $this->assertSame(
            ['time' => 'ganzer Tag', 'program' => 'Challenge', 'activity' => 'Übungstische'],
            $this->overview()['2026-11-28'][1]['rows'][0],
        );
    }

    /** @param array<int, array{label: string, rooms: list<object|null>}> $rooms */
    private function practice(array $rooms): void
    {
        $this->mock(PracticeTables::class)->shouldReceive('roomsByProgram')->andReturn($rooms);
    }

    private function overview(int $days = 1): array
    {
        $event = new Event;
        $event->forceFill(['id' => 1, 'date' => '2026-11-28', 'days' => $days]);

        return (new RoomUsageSpreadsheetSource($event, []))->overview();
    }

    /** @param array<int, int|null> $people */
    private function rows(array $people = [], int $days = 1): array
    {
        $event = new Event;
        $event->forceFill(['id' => 1, 'date' => '2026-11-28', 'days' => $days]);

        return (new RoomUsageSpreadsheetSource($event, $people))->document()->sheets[0]->rows;
    }

    /** @param list<object> $rows */
    private function activities(array $rows): void
    {
        $this->mock(ActivityFetcherService::class)->shouldReceive('fetchActivities')->andReturn(collect($rows));
    }

    private function activity(int $group, ?int $room, string $start, string $end, string $name, ?int $program, string $day = '2026-11-28'): object
    {
        return (object) [
            'activity_group_id' => $group,
            'room_id' => $room,
            'room_type_id' => crc32($name),
            'room_type_name' => $name,
            'extra_block_id' => null,
            'start_time' => "$day $start:00",
            'end_time' => "$day $end:00",
            'group_atd_name' => $name,
            'group_first_program_id' => $program,
        ];
    }

    private function team(int $id, int $program, string $name, ?int $room): void
    {
        DB::table('team')->insert(['id' => $id, 'event' => 1, 'first_program' => $program, 'name' => $name]);
        DB::table('team_plan')->insert(['plan' => 1, 'team' => $id, 'room' => $room]);
    }
}
