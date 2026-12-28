<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Services\ActivityFetcherService;
use App\Services\PublicPlanService;
use App\Services\RoleFetcherService;
use App\Services\RolesPreviewGridService;
use App\Services\SlotBlockPlanSyncService;
use App\Support\TeamSlotSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Slot blocks show up once per team, in the program of the team (FLOW-1583). */
class SlotBlockPlansTest extends TestCase
{
    private const E = FirstProgram::EXPLORE->value;

    private const C = FirstProgram::CHALLENGE->value;

    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        Schema::create('table_event', function (Blueprint $table) {
            $table->id();
            foreach (['event', 'first_program', 'table_number', 'table_name'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('room', function (Blueprint $table) {
            $table->id();
            foreach (['event', 'name', 'navigation_instruction', 'is_accessible', 'sequence'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('room_type_room', function (Blueprint $table) {
            $table->id();
            foreach (['event', 'room_type', 'room'] as $column) {
                $table->string($column)->nullable();
            }
        });

        $this->plan = GeneratorSchema::plan([self::E, self::C], []);
        $event = (int) DB::table('plan')->where('id', $this->plan)->value('event');
        foreach ([self::E => 'Explorer', self::C => 'Challenger'] as $program => $name) {
            $team = DB::table('team')->insertGetId(['event' => $event, 'first_program' => $program, 'name' => $name]);
            DB::table('team_plan')->insert(['plan' => $this->plan, 'team' => $team, 'team_number_plan' => 3, 'noshow' => 0]);
        }
    }

    public function test_slot_activity_of_a_program_comes_once_though_another_program_has_the_same_number(): void
    {
        $block = $this->slotBlock(self::C, 'Fotobox');
        $this->assign($block, self::C, 3, '10:00');

        app(SlotBlockPlanSyncService::class)->applyToPlan($this->plan);

        $rows = app(ActivityFetcherService::class)->fetchActivities($this->plan)
            ->filter(fn ($row) => (int) $row->extra_block_id === $block);
        $this->assertCount(1, $rows);
    }

    public function test_joint_slot_block_is_written_in_the_program_of_each_team(): void
    {
        $block = $this->slotBlock(FirstProgram::JOINT->value, 'Fotobox');
        $this->assign($block, self::E, 3, '10:00');
        $this->assign($block, self::C, 3, '10:30');

        app(SlotBlockPlanSyncService::class)->applyToPlan($this->plan);

        $written = DB::table('activity as a')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('a.extra_block', $block)
            ->orderBy('a.start')
            ->get(['d.code', 'a.start', 'a.slot_team'])
            ->map(fn ($row) => "{$row->code} {$row->start} {$row->slot_team}")
            ->all();
        $this->assertSame([
            'e_slot_block 2027-01-16 10:00:00 3',
            'c_slot_block 2027-01-16 10:30:00 3',
        ], $written);
        $this->assertSame(2, DB::table('activity_group')->where('plan', $this->plan)->count());
    }

    public function test_team_plan_shows_only_the_own_entry_of_a_joint_slot_block(): void
    {
        $block = $this->slotBlock(FirstProgram::JOINT->value, 'Fotobox');
        $this->assign($block, self::E, 3, '10:00');
        $this->assign($block, self::C, 3, '10:30');
        $this->assign($block, self::C, 4, '11:00');

        app(SlotBlockPlanSyncService::class)->applyToPlan($this->plan);

        $payload = app(PublicPlanService::class)->getSchedule($this->plan, [
            'role' => 3, 'team' => 3, 'expired' => 'yes', 'now' => '2027-01-16 08:00',
        ]);
        $starts = collect($payload['groups'])
            ->flatMap(fn (array $group) => $group['activities'])
            ->filter(fn (array $activity) => (int) ($activity['extra_block_id'] ?? 0) === $block)
            ->map(fn (array $activity) => substr((string) $activity['start_time'], 11, 5))
            ->values()
            ->all();
        $this->assertSame(['10:30'], $starts);
    }

    public function test_team_plan_lists_the_own_slot_in_time_order(): void
    {
        $block = $this->slotBlock(FirstProgram::JOINT->value, 'Fotobox');
        $this->assign($block, self::C, 2, '09:00');
        $this->assign($block, self::C, 3, '11:00');
        $briefing = DB::table('m_activity_type_detail')->where('code', 'c_briefing')->value('id');
        $group = DB::table('activity_group')->insertGetId(['plan' => $this->plan, 'activity_type_detail' => $briefing]);
        DB::table('activity')->insert([
            'activity_group' => $group, 'activity_type_detail' => $briefing,
            'start' => '2027-01-16 10:00:00', 'end' => '2027-01-16 10:30:00',
        ]);

        app(SlotBlockPlanSyncService::class)->applyToPlan($this->plan);

        $payload = app(PublicPlanService::class)->getSchedule($this->plan, [
            'role' => 3, 'team' => 3, 'expired' => 'yes', 'now' => '2027-01-16 08:00',
        ]);
        $starts = collect($payload['groups'])->map(fn (array $group) => substr((string) $group['start_time'], 11, 5))->all();
        $this->assertSame(['10:00', '11:00'], $starts);
    }

    public function test_team_schedule_finds_a_joint_slot_block(): void
    {
        $block = $this->slotBlock(FirstProgram::JOINT->value, 'Fotobox');
        $this->assign($block, self::E, 3, '10:00');
        $this->assign($block, self::C, 3, '10:30');

        app(SlotBlockPlanSyncService::class)->applyToPlan($this->plan);

        $challenge = TeamSlotSchedule::bySlot($this->plan, self::C)[3] ?? [];
        $this->assertSame([['start' => '2027-01-16 10:30:00', 'end' => '2027-01-16 10:45:00', 'label' => 'Fotobox']], $challenge);
        $explore = TeamSlotSchedule::bySlot($this->plan, self::E)[3] ?? [];
        $this->assertSame([['start' => '2027-01-16 10:00:00', 'end' => '2027-01-16 10:15:00', 'label' => 'Fotobox']], $explore);
    }

    public function test_roles_preview_shows_a_column_per_slot_block_and_program(): void
    {
        foreach (['e_mode' => 1, 'e_teams' => 4, 'c_mode' => 1, 'c_teams' => 4] as $name => $value) {
            DB::table('plan_param_value')->insert([
                'plan' => $this->plan,
                'parameter' => DB::table('m_parameter')->where('name', $name)->value('id'),
                'set_value' => $value,
            ]);
        }
        $roles = Mockery::mock(RoleFetcherService::class);
        $roles->shouldReceive('fetchRoles')->andReturn(collect());
        $this->app->instance(RoleFetcherService::class, $roles);

        $joint = $this->slotBlock(FirstProgram::JOINT->value, 'Fotobox');
        $this->assign($joint, self::E, 3, '10:00');
        $this->assign($joint, self::C, 3, '10:00');
        $this->assign($joint, self::C, 4, '10:00');
        $own = $this->slotBlock(self::C, 'Interview');
        $this->assign($own, self::C, 1, '11:00');
        $this->assign($own, self::C, 2, '11:05');

        $grid = app(RolesPreviewGridService::class)->build($this->plan);

        $columns = collect($grid['programs'])->mapWithKeys(fn (array $program) => [
            $program['id'] => collect($program['columns'])->pluck('title')->all(),
        ])->all();
        $this->assertSame([self::E => ['Fotobox'], self::C => ['Fotobox', 'Interview']], $columns);

        $cells = collect($grid['eventsByDay'])->flatMap(fn (array $day) => $day['events'])
            ->map(fn (array $event) => $event['column_key'].' '.$event['start']->format('H:i').' '
                .collect($event['team_labels'] ?? [])->pluck('no')->implode(','))
            ->sort()->values()->all();
        $this->assertSame([
            "s{$joint}_".self::E.' 10:00 3',
            "s{$joint}_".self::C.' 10:00 3,4',
            "s{$own}_".self::C.' 11:00 1',
            "s{$own}_".self::C.' 11:15 2',
        ], $cells);
        $this->assertTrue($grid['has_overlaps']);

        $html = view('preview.roles-grid', [
            'programs' => $grid['programs'],
            'eventsByDay' => $grid['eventsByDay'],
            'hasOverlaps' => $grid['has_overlaps'],
        ])->render();
        $this->assertStringContainsString('>Interview</th>', $html);
        $this->assertStringContainsString('Fotobox (<span data-team-tooltip="Challenger">T03</span>) (<span data-team-tooltip="Fehlendes Team">T04</span>)', $html);
    }

    private function slotBlock(int $program, string $name): int
    {
        return DB::table('extra_block')->insertGetId([
            'plan' => $this->plan, 'first_program' => $program, 'name' => $name,
            'duration' => 15, 'active' => 1, 'type' => 'slot',
        ]);
    }

    private function assign(int $block, int $program, int $teamNumber, string $time): void
    {
        DB::table('slot_block_team')->insert([
            'extra_block' => $block, 'first_program' => $program,
            'team_number_plan' => $teamNumber, 'start' => "2027-01-16 {$time}:00",
        ]);
    }
}
