<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Models\ExtraBlock;
use App\Services\AfternoonBlockOrderService;
use App\Services\PlanGeneratorService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** FLOW-1346: the planner's own Nachmittag block, checked on whole generated plans. */
class OwnAfternoonBlockTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    private const JOINT = FirstProgram::JOINT->value;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        (require database_path('migrations/2026_12_19_120000_add_afternoon_block.php'))->up();
        (require database_path('migrations/2026_12_19_130000_add_separate_rooms_to_extra_block.php'))->up();
    }

    /** @return array<string, array{list<int>, array<string, int>}> */
    public static function setups(): array
    {
        $both = ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4, 'f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4];

        return [
            'Challenge' => [[self::C], ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4]],
            'Future' => [[self::F8], ['f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4]],
            'both A' => [[self::C, self::F8], $both + ['c+f8_flip_after_round' => 1]],
            'both B' => [[self::C, self::F8], $both],
            'both C' => [[self::C, self::F8], $both + ['g_separate_rooms' => 1]],
        ];
    }

    #[DataProvider('setups')]
    public function test_switched_off_block_changes_nothing(array $programs, array $params): void
    {
        $plan = GeneratorSchema::plan($programs, $params);
        $before = $this->generate($plan);
        $this->assertNotEmpty($before);

        $this->block($plan, ['active' => false]);
        $this->assertSame($before, $this->generate($plan));
    }

    #[DataProvider('setups')]
    public function test_own_pauses_are_the_only_gap_at_every_position(array $programs, array $params): void
    {
        $plan = GeneratorSchema::plan($programs, $params);
        $separate = isset($params['g_separate_rooms']);
        $program = $separate ? self::C : self::JOINT;
        $ownCode = $separate ? 'c_afternoon_block' : 'g_afternoon_block';

        foreach ([[0, 0], [10, 15]] as [$before, $after]) {
            $this->block($plan, ['separate_rooms' => $separate, 'first_program' => $program, 'buffer_before' => $before, 'duration' => 20, 'buffer_after' => $after]);
            $ids = app(AfternoonBlockOrderService::class)->resolvedBlocks($plan)->pluck('id');
            $own = $this->rowId($ownCode);
            $others = $ids->reject(fn ($id) => $id === $own)->values()->all();

            for ($position = 0; $position <= count($others); $position++) {
                $order = $others;
                array_splice($order, $position, 0, [$own]);
                app(AfternoonBlockOrderService::class)->saveOrder($plan, $order);
                $this->generate($plan);

                $stage = $this->stage($plan, $separate ? self::C : null);
                $index = $stage->search(fn ($row) => $row->code === $ownCode);
                $this->assertNotFalse($index, "missing at position {$position}");
                $row = $stage[$index];
                $this->assertSame(20, $this->minutes($row->start, $row->end));

                $previous = $stage[$index - 1];
                if (! str_contains($previous->code, 'round')) {
                    $this->assertSame($before, $this->minutes($previous->end, $row->start), "before, position {$position}");
                }
                $next = $stage[$index + 1] ?? null;
                if ($next !== null && $next->code !== 'awards') {
                    // A Future game round may wait longer for its teams from judging.
                    str_starts_with($next->code, 'f8_round')
                        ? $this->assertGreaterThanOrEqual($after, $this->minutes($row->end, $next->start))
                        : $this->assertSame($after, $this->minutes($row->end, $next->start), "after, position {$position}");
                }
            }
        }
    }

    public function test_block_at_the_end_replaces_the_pause_before_the_awards(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['Challenge']);
        $this->block($plan, ['buffer_before' => 0, 'duration' => 60, 'buffer_after' => 0]);
        $this->generate($plan);

        $own = $this->activity($plan, 'g_afternoon_block');
        $this->assertSame($own->end, $this->activity($plan, 'c_awards')->start);
    }

    public function test_shared_block_rests_in_separate_rooms_whatever_its_program(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['both C']);
        $without = $this->generate($plan);

        foreach ([self::JOINT, self::C, self::F8] as $program) {
            $this->block($plan, ['first_program' => $program]);
            $this->assertSame($without, $this->generate($plan));
        }
    }

    public function test_separate_blocks_rest_on_the_shared_stage(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['both B']);
        $without = $this->generate($plan);
        $this->block($plan, ['separate_rooms' => true, 'first_program' => self::C]);
        $this->block($plan, ['separate_rooms' => true, 'first_program' => self::F8]);

        $this->assertSame($without, $this->generate($plan));
    }

    public function test_separate_rooms_take_one_block_per_program_without_moving_the_other(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['both C']);
        $codes = app(AfternoonBlockOrderService::class)->resolvedBlocks($plan)->pluck('first_program', 'code');
        $this->assertSame(self::C, $codes['c_afternoon_block']);
        $this->assertSame(self::F8, $codes['f8_afternoon_block']);
        $this->assertArrayNotHasKey('g_afternoon_block', $codes);

        $this->generate($plan);
        $f8Stage = $this->stage($plan, self::F8)->map(fn ($row) => [$row->code, $row->start, $row->end]);

        $this->block($plan, ['separate_rooms' => true, 'first_program' => self::C, 'duration' => 30]);
        $this->generate($plan);
        $this->assertEquals($f8Stage, $this->stage($plan, self::F8)->map(fn ($row) => [$row->code, $row->start, $row->end]));

        $this->block($plan, ['separate_rooms' => true, 'first_program' => self::F8, 'duration' => 45]);
        $this->generate($plan);
        $challenge = $this->activity($plan, 'c_afternoon_block');
        $future = $this->activity($plan, 'f8_afternoon_block');
        $this->assertSame(30, $this->minutes($challenge->start, $challenge->end));
        $this->assertSame(45, $this->minutes($future->start, $future->end));
        $this->assertNotSame($challenge->extra_block, $future->extra_block);
    }

    public function test_block_of_a_program_that_is_off_stays_out(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['Challenge']);
        $without = $this->generate($plan);
        $this->block($plan, ['first_program' => self::F8]);

        $this->assertSame($without, $this->generate($plan));
    }

    public function test_free_block_update_keeps_the_own_block(): void
    {
        $plan = GeneratorSchema::plan(...self::setups()['Challenge']);
        $this->block($plan, []);
        $this->generate($plan);
        app(PlanGeneratorService::class)->generateLite($plan);

        $this->assertNotNull($this->activity($plan, 'g_afternoon_block'));
    }

    public function test_row_is_last_by_default_and_missing_at_finale_and_explore_only(): void
    {
        $codes = fn (int $plan) => app(AfternoonBlockOrderService::class)->resolvedBlocks($plan)->pluck('code');

        $this->assertSame('g_afternoon_block', $codes(GeneratorSchema::plan([self::C], []))->last());
        $this->assertNotContains('g_afternoon_block', $codes(GeneratorSchema::plan([self::C], [], level: 3)));
        $this->assertCount(0, $codes(GeneratorSchema::plan([FirstProgram::EXPLORE->value], [])));
    }

    public function test_api_keeps_one_block_per_row_and_allows_zero_pauses(): void
    {
        $this->withoutMiddleware();
        $plan = GeneratorSchema::plan([self::C], []);
        $url = "/api/plans/{$plan}/afternoon/own-blocks";

        $this->getJson($url)->assertOk()
            ->assertJsonPath('blocks.g_afternoon_block.active', false)
            ->assertJsonPath('blocks.g_afternoon_block.buffer_before', 5)
            ->assertJsonPath('blocks.f8_afternoon_block.first_program', self::F8);

        $data = [
            'active' => true, 'name' => 'Sponsoren', 'first_program' => self::JOINT,
            'buffer_before' => 0, 'duration' => 10, 'buffer_after' => 0, 'public_time' => true,
        ];
        $shared = "{$url}/g_afternoon_block";
        $this->putJson($shared, $data)->assertOk();
        $this->putJson($shared, ['active' => false, 'first_program' => self::C] + $data)->assertOk()
            ->assertJsonPath('block.active', false)
            ->assertJsonPath('block.name', 'Sponsoren')
            ->assertJsonPath('block.buffer_after', 0);
        $this->assertSame(1, ExtraBlock::where('plan', $plan)->count());

        // Same program as the shared one, still a block of its own; the row decides the program.
        foreach (['Challenge', 'Challenge neu'] as $name) {
            $this->putJson("{$url}/c_afternoon_block", ['name' => $name, 'first_program' => self::F8] + $data)->assertOk()
                ->assertJsonPath('block.first_program', self::C);
        }
        $this->putJson("{$url}/f8_afternoon_block", ['name' => 'Future'] + $data)->assertOk();
        $this->assertSame(3, ExtraBlock::where('plan', $plan)->count());
        $this->getJson($url)->assertOk()
            ->assertJsonPath('blocks.g_afternoon_block.name', 'Sponsoren')
            ->assertJsonPath('blocks.c_afternoon_block.name', 'Challenge neu')
            ->assertJsonPath('blocks.f8_afternoon_block.name', 'Future');

        $this->putJson($shared, ['buffer_before' => -5] + $data)->assertUnprocessable();
        $this->putJson($shared, ['duration' => 0] + $data)->assertUnprocessable();
        $this->putJson("{$url}/c_presentations", $data)->assertNotFound();
    }

    /** @return list<string> */
    private function generate(int $plan): array
    {
        $groups = DB::table('activity_group')->where('plan', $plan)->pluck('id');
        DB::table('activity')->whereIn('activity_group', $groups)->delete();
        DB::table('activity_group')->whereIn('id', $groups)->delete();
        DB::table('match')->where('plan', $plan)->delete();
        PlanGeneratorCore::generate($plan);

        return GeneratorSchema::dump($plan);
    }

    /** @param  array<string, mixed>  $data */
    private function block(int $plan, array $data): void
    {
        $key = ['plan' => $plan, 'type' => 'afternoon', 'separate_rooms' => $data['separate_rooms'] ?? false];
        if ($key['separate_rooms']) {
            $key['first_program'] = $data['first_program'];
        }
        ExtraBlock::updateOrCreate($key, $data + [
            'active' => true, 'first_program' => self::JOINT, 'name' => 'Sponsoren',
            'buffer_before' => 5, 'duration' => 5, 'buffer_after' => 5,
        ]);
    }

    private function rowId(string $code): int
    {
        return (int) DB::table('m_activity_type_detail')->where('code', $code)->value('id');
    }

    /** Stage groups from the last morning round on, robot checks included. */
    private function stage(int $plan, ?int $program): \Illuminate\Support\Collection
    {
        $rows = DB::table('activity_group as g')
            ->join('activity as a', 'a.activity_group', '=', 'g.id')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)
            ->when($program !== null, fn ($q) => $q->where('d.first_program', $program))
            ->groupBy('g.id', 'd.code')
            ->orderBy('start')
            ->get(['g.id', 'd.code', DB::raw('MIN(a.start) as start'), DB::raw('MAX(a.end) as end')])
            ->each(function ($row) {
                // The time for changeovers comes after the last presentation and belongs to the stage block.
                if (str_ends_with($row->code, '_presentations')) {
                    $row->end = date('Y-m-d H:i:s', strtotime($row->end) + 5 * 60);
                }
            });

        $stage = $rows->filter(fn ($row) => preg_match('/^(r_round|f8_round|r_final|c_presentations|f8_presentations|.*_afternoon_block)/', $row->code))->values();
        $this->assertNotEmpty($stage, $rows->pluck('code')->unique()->implode(', '));

        return $stage;
    }

    private function activity(int $plan, string $code): ?object
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)->where('d.code', $code)
            ->first(['a.start', 'a.end', 'a.extra_block']);
    }

    private function minutes(string $from, string $to): int
    {
        return intdiv(strtotime($to) - strtotime($from), 60);
    }
}
