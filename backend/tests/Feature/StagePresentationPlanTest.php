<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Http\Controllers\Api\TeamController;
use App\Models\Event;
use App\Print\GesamtplanAssembler;
use App\Print\RoleSheetAssembler;
use App\Print\RoomSheetAssembler;
use App\Services\CockpitResetService;
use App\Services\CockpitStagePresentationService;
use App\Services\EventAttentionService;
use App\Services\PublicPlanService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** FLOW-1460: teams on stage, from the generator to the online schedule and print. */
class StagePresentationPlanTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    private const CODES = [self::C => 'c_presentations', self::F8 => 'f8_presentations'];

    /** @var array<int, array<int, int>> program => plan number => team id */
    private array $teams = [];

    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        foreach (glob(database_path('migrations/2026_12_19_*.php')) as $migration) {
            (require $migration)->up();
        }
        foreach ([
            'team' => ['name', 'event', 'first_program', 'team_number_hot', 'organization', 'location'],
            'team_plan' => ['team', 'plan', 'team_number_plan', 'room', 'noshow'],
            'stage_presentation' => ['event', 'first_program', 'locked', 'locked_at', 'created_at', 'updated_at'],
            'stage_presentation_team' => ['stage_presentation', 'slot', 'team'],
            'room' => ['event', 'name', 'navigation_instruction', 'sequence', 'is_accessible'],
            'room_type_room' => ['room_type', 'room', 'event'],
            'check_in' => ['event', 'subject_type', 'subject_id', 'status', 'reception_note', 'created_at', 'updated_at'],
            'scor_event' => ['event', 'public_rounds'],
            'contao_public_rounds' => ['event_id', 'vr1', 'vr2', 'vr3', 'vf', 'hf'],
            'publication' => ['event', 'level', 'last_change'],
            'table_event' => ['event', 'first_program', 'table_number', 'table_name'],
        ] as $name => $columns) {
            Schema::dropIfExists($name);
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) {
                    $table->addColumn('integer', $column)->nullable();
                }
            });
        }
        $this->mock(EventAttentionService::class)->shouldReceive('updateEventAttentionStatus');

        $this->plan = GeneratorSchema::plan([self::C, self::F8], [
            'c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4, 'f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4,
            'c_presentations' => 3, 'c_duration_presentation' => 5, 'f8_presentations' => 2, 'f8_duration_presentation' => 10,
        ]);
        Schema::table('event', function (Blueprint $table) {
            foreach (['slug', 'check_in_enabled', 'cockpit_enabled', 'qrcode', 'wifi_ssid', 'wifi_qrcode', 'wifi_password', 'wifi_instruction', 'link'] as $column) {
                $table->string($column)->nullable();
            }
        });
        DB::table('event')->update(['name' => 'Testort']);
        foreach ([self::C => 12, self::F8 => 11] as $program => $count) {
            for ($number = 1; $number <= $count; $number++) {
                $team = DB::table('team')->insertGetId([
                    'name' => "Team {$program}-{$number}", 'event' => 1, 'first_program' => $program, 'team_number_hot' => $program * 100 + $number,
                ]);
                DB::table('team_plan')->insert(['team' => $team, 'plan' => $this->plan, 'team_number_plan' => $number]);
                $this->teams[$program][$number] = $team;
            }
        }
        $this->generate();
    }

    public function test_generator_writes_presentations_back_to_back_with_free_team_slots(): void
    {
        foreach ([self::C => [3, 5], self::F8 => [2, 10]] as $program => [$count, $minutes]) {
            $rows = $this->presentations($program);
            $this->assertCount($count, $rows);
            $this->assertCount(1, $rows->pluck('activity_group')->unique());
            foreach ($rows as $index => $row) {
                $this->assertNull($row->jury_team);
                $this->assertSame($minutes * 60, strtotime($row->end) - strtotime($row->start));
                if ($index > 0) {
                    $this->assertSame($rows[$index - 1]->end, $row->start);
                }
            }
        }
    }

    public function test_locking_fills_the_plan_and_unlocking_empties_it(): void
    {
        $this->select(self::C, [7, null, 2]);
        $this->assertSame([null, null, null], $this->numbers(self::C), 'Not before the lock');

        $this->lock(self::C);
        $this->assertSame([7, null, 2], $this->numbers(self::C));
        $this->assertSame([null, null], $this->numbers(self::F8), 'The other program stays as it is');

        $this->lock(self::C, false);
        $this->assertSame([null, null, null], $this->numbers(self::C));

        $this->lock(self::C);
        app(CockpitStagePresentationService::class)->reset($this->event());
        $this->assertSame([null, null, null], $this->numbers(self::C));
    }

    public function test_locked_teams_return_after_generating_again(): void
    {
        $this->select(self::C, [7, 3, 2]);
        $this->lock(self::C);
        $this->select(self::F8, [1, 7]);

        $this->generate();

        $this->assertSame([7, 3, 2], $this->numbers(self::C));
        $this->assertSame([null, null], $this->numbers(self::F8));
    }

    public function test_new_plan_numbers_keep_the_team_on_stage(): void
    {
        $this->select(self::C, [1, 2, 3]);
        $this->lock(self::C);

        $order = collect($this->teams[self::C])->map(fn (int $team, int $number) => ['team_id' => $team, 'order' => 13 - $number]);
        $response = app(TeamController::class)->updateOrder(
            Request::create('/', 'POST', ['program' => 'CHALLENGE', 'order' => $order->values()->all()]),
            $this->event(),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([12, 11, 10], $this->numbers(self::C));
    }

    public function test_plan_with_another_number_of_presentations_is_left_alone(): void
    {
        // As in plans generated before: one activity for the whole block.
        $rows = $this->presentations(self::C);
        DB::table('activity')->whereIn('id', $rows->slice(1)->pluck('id'))->delete();

        $this->select(self::C, [7, 3, 2]);
        $this->lock(self::C);

        $this->assertSame([null], $this->numbers(self::C));
        $sections = collect(app(CockpitStagePresentationService::class)->state($this->event())['programs'])->keyBy('program');
        $this->assertTrue($sections['CHALLENGE']['locked']);
        $this->assertFalse($sections['CHALLENGE']['in_plan']);
        $this->assertTrue($sections['FUTURE_8']['in_plan']);
    }

    public function test_online_schedule_shows_the_teams_and_keeps_the_stage_for_everyone(): void
    {
        $this->select(self::C, [7, null, 2]);
        $this->select(self::F8, [2, 7]);
        $this->lock(self::C);
        $this->lock(self::F8);
        DB::table('team_plan')->where('team', $this->teams[self::C][2])->update(['noshow' => 1]);

        // Plan numbers exist in both programs, so each program has to bring its own team.
        $challenge = $this->online(['role' => 6]);
        $this->assertSame(['Team 3-7', null, 'Team 3-2'], array_column($challenge, 'team_name'));
        $this->assertSame([false, false, true], array_column($challenge, 'jury_team_noshow'));
        $this->assertSame(['Team 8-2', 'Team 8-7'], array_column($this->online(['role' => 24], self::F8), 'team_name'));

        foreach ([7, 2, 5] as $team) {
            $this->assertCount(3, $this->online(['role' => 3, 'team' => $team]), "Team {$team} watches or presents");
        }
    }

    public function test_print_keeps_one_block_without_teams(): void
    {
        DB::table('room')->insert(['id' => 1, 'event' => 1, 'name' => 'Aula', 'sequence' => 1]);
        $first = $this->presentations(self::C)->first();
        DB::table('room_type_room')->insert([
            'room_type' => DB::table('activity')->where('id', $first->id)->value('room_type'), 'room' => 1, 'event' => 1,
        ]);
        $this->select(self::C, [7, 3, 2]);
        $this->lock(self::C);

        $start = substr($first->start, 11, 5);
        $end = substr($this->presentations(self::C)->last()->end, 11, 5);
        $name = 'Forschung auf der Bühne';

        $plan = app(GesamtplanAssembler::class)->assemble($this->plan)['sections'][0]['ablauf'];
        $this->assertSame([[$start, $end, $name]], $this->printed($plan, $name));

        $room = app(RoomSheetAssembler::class)->assemble($this->plan)['sections'][0];
        $this->assertSame([[$start, $end, $name]], $this->printed($room['activities'], $name));

        $sheets = app(RoleSheetAssembler::class)->assemble($this->plan, [3])['sections'];
        $this->assertCount(12, $sheets);
        foreach ($sheets as $sheet) {
            $this->assertSame([[$start, $end, $name]], $this->printed($sheet['ablauf'], $name), $sheet['subject']);
        }
    }

    public function test_slide_show_keeps_one_block(): void
    {
        $this->select(self::C, [7, 3, 2]);
        $this->lock(self::C);
        $time = substr($this->presentations(self::C)[1]->start, 11, 5);
        DB::table('publication')->insert(['event' => DB::table('plan')->where('id', $this->plan)->value('event'), 'level' => 4]);

        $groups = $this->getJson("/api/plans/action-now/{$this->plan}?role=6&point_in_time={$time}")->assertOk()->json('groups');
        $stage = collect($groups)->firstWhere('group_meta.activity_type_code', 'c_presentations');

        $this->assertCount(1, $stage['activities']);
        $this->assertNull($stage['activities'][0]['team_name']);
        $this->assertSame($this->presentations(self::C)->last()->end, $stage['end_time']);
    }

    public function test_cockpit_reset_takes_back_the_day(): void
    {
        $this->seedDay();

        app(CockpitResetService::class)->reset($this->event(), attendance: false);

        $this->assertSame([null, null, null], $this->numbers(self::C));
        $this->assertSame(0, DB::table('stage_presentation')->count());
        $this->assertSame([2], DB::table('contao_public_rounds')->pluck('event_id')->all(), 'Other events keep theirs');
        $rounds = DB::table('scor_event')->where('event', 1)->value('public_rounds');
        $this->assertSame([5], json_decode($rounds), 'The last round is not released in the Cockpit');
        $this->assertSame(2, DB::table('check_in')->count());
        $this->assertSame(2, DB::table('team_plan')->where('noshow', 1)->count());

        app(CockpitResetService::class)->reset($this->event(), attendance: true);

        $this->assertSame(0, DB::table('check_in')->count());
        $this->assertSame(
            [$this->teams[self::C][5]],
            DB::table('team_plan')->where('noshow', 1)->pluck('team')->all(),
            'A no-show from the team list stays',
        );
    }

    public function test_cockpit_reset_without_any_input(): void
    {
        app(CockpitResetService::class)->reset($this->event(), attendance: true);

        $this->assertSame(0, DB::table('scor_event')->count());
    }

    private function seedDay(): void
    {
        $this->select(self::C, [7, 3, 2]);
        $this->lock(self::C);
        DB::table('contao_public_rounds')->insert([['event_id' => 1, 'vr1' => 1], ['event_id' => 2, 'vr1' => 1]]);
        DB::table('scor_event')->insert(['event' => 1, 'public_rounds' => '[1,2,5]']);
        foreach ([1 => 'checked_in', 4 => 'no_show'] as $number => $status) {
            DB::table('check_in')->insert([
                'event' => 1, 'subject_type' => 'team', 'subject_id' => $this->teams[self::C][$number], 'status' => $status,
            ]);
        }
        DB::table('team_plan')->whereIn('team', [$this->teams[self::C][4], $this->teams[self::C][5]])->update(['noshow' => 1]);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function printed(array $rows, string $name): array
    {
        return collect($rows)
            ->filter(fn (array $row) => str_contains($row['action'], $name))
            ->map(fn (array $row) => [$row['start'], $row['end'], $row['action']])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function online(array $query, int $program = self::C): array
    {
        $schedule = app(PublicPlanService::class)->getSchedule($this->plan, $query + ['expired' => 'yes']);
        $group = collect($schedule['groups'])->firstWhere('group_meta.activity_type_code', self::CODES[$program]);

        return $group['activities'] ?? [];
    }

    /** @param  list<int|null>  $numbers */
    private function select(int $program, array $numbers): void
    {
        app(CockpitStagePresentationService::class)->saveSelection(
            $this->event(),
            FirstProgram::from($program)->name,
            array_map(fn (?int $number) => $number === null ? null : $this->teams[$program][$number], $numbers),
        );
    }

    private function lock(int $program, bool $locked = true): void
    {
        app(CockpitStagePresentationService::class)->setLock($this->event(), FirstProgram::from($program)->name, $locked);
    }

    private function event(): Event
    {
        return Event::query()->findOrFail(1);
    }

    /** @return list<int|null> */
    private function numbers(int $program): array
    {
        return $this->presentations($program)
            ->map(fn (object $row) => $row->jury_team === null ? null : (int) $row->jury_team)
            ->all();
    }

    private function presentations(int $program): Collection
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $this->plan)
            ->where('d.code', self::CODES[$program])
            ->orderBy('a.start')
            ->get(['a.id', 'a.activity_group', 'a.start', 'a.end', 'a.jury_team']);
    }

    private function generate(): void
    {
        DB::table('activity')->delete();
        DB::table('activity_group')->delete();
        DB::table('match')->delete();
        PlanGeneratorCore::generate($this->plan);
    }
}
