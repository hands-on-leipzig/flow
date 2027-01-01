<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\ExploreMode;
use App\Enums\FirstProgram;
use App\Services\RolesPreviewGridService;
use App\Services\TeamsPreviewGridService;
use App\Support\ExploreGroupColor;
use Illuminate\Support\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Two Explore groups (morning and afternoon) in one day, beside every lead the generator knows. */
class TwoExploreGroupsTest extends TestCase
{
    private const E = FirstProgram::EXPLORE->value;

    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    /** Uneven on purpose, so that a missing offset for group 2 shows. */
    private const E1 = ['e1_teams' => 8, 'e1_lanes' => 2];

    private const E2 = ['e2_teams' => 5, 'e2_lanes' => 1];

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
    }

    /** @return array<string, array{list<int>, array<string, int>}> */
    public static function setups(): array
    {
        $c = ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4];
        $f8 = ['f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4];
        $explore = self::E1 + self::E2 + ['e_teams' => 13];
        $decoupled = ['e_mode' => ExploreMode::DECOUPLED_BOTH->value];
        $hybrid = ['e_mode' => ExploreMode::HYBRID_BOTH->value];

        return [
            'decoupled, Explore only' => [[self::E], $explore + $decoupled],
            'decoupled, Challenge' => [[self::E, self::C], $explore + $decoupled + $c],
            'decoupled, Future' => [[self::E, self::F8], $explore + $decoupled + $f8],
            'decoupled, both A' => [[self::E, self::C, self::F8], $explore + $decoupled + $c + $f8 + ['c+f8_flip_after_round' => 1]],
            'decoupled, both B' => [[self::E, self::C, self::F8], $explore + $decoupled + $c + $f8],
            'decoupled, both C' => [[self::E, self::C, self::F8], $explore + $decoupled + $c + $f8 + ['g_separate_rooms' => 1]],
            'hybrid, Challenge' => [[self::E, self::C], $explore + $hybrid + $c],
            'hybrid, Future' => [[self::E, self::F8], $explore + $hybrid + $f8],
            'hybrid, both A' => [[self::E, self::C, self::F8], $explore + $hybrid + $c + $f8 + ['c+f8_flip_after_round' => 1]],
            'hybrid, both B' => [[self::E, self::C, self::F8], $explore + $hybrid + $c + $f8],
            'hybrid, both C' => [[self::E, self::C, self::F8], $explore + $hybrid + $c + $f8 + ['g_separate_rooms' => 1]],
        ];
    }

    #[DataProvider('setups')]
    public function test_both_groups_are_complete_and_apart(array $programs, array $params): void
    {
        $plan = GeneratorSchema::plan($programs, $params);
        PlanGeneratorCore::generate($plan);
        $rows = $this->activities($plan);
        $hybrid = $params['e_mode'] === ExploreMode::HYBRID_BOTH->value;

        // Each group has its own pieces.
        foreach ([1, 2] as $group) {
            $codes = $rows->where('explore_group', $group)->pluck('code')->unique()->values()->all();
            foreach (['e'.$group.'_briefing_coach', 'e'.$group.'_briefing_judge', 'e_with_team', 'e_scoring', 'e_deliberations', 'e_exhibition', 'e_end'] as $code) {
                $this->assertContains($code, $codes, "group {$group}: {$code}");
            }
        }
        if ($hybrid) {
            $this->assertCount(1, $rows->where('code', 'g_opening'));
        } else {
            $this->assertCount(1, $rows->where('code', 'e1_opening')->where('explore_group', 1));
        }
        $this->assertCount(1, $rows->where('code', 'e2_opening')->where('explore_group', 2));
        $this->assertCount(1, $rows->where('code', 'e1_awards')->where('explore_group', 1));
        $this->assertCount(1, $rows->where('code', $hybrid ? 'g_awards' : 'e2_awards'));

        // Teams and judge groups of group 2 count on after group 1, each team judged once.
        $judged = $rows->where('code', 'e_with_team');
        $teams1 = self::E1['e1_teams'];
        $lanes1 = self::E1['e1_lanes'];
        $this->assertSame(range(1, $teams1 + self::E2['e2_teams']), $judged->pluck('jury_team')->map(fn ($t) => (int) $t)->sort()->values()->all());
        foreach ($judged as $row) {
            $group = (int) $row->jury_team <= $teams1 ? 1 : 2;
            $this->assertSame($group, (int) $row->explore_group, "team {$row->jury_team}");
            $this->assertSame($group, (int) $row->jury_lane <= $lanes1 ? 1 : 2, "lane {$row->jury_lane}");
        }

        // No judge group is in two places at once.
        foreach ($rows->whereIn('code', ['e_with_team', 'e_scoring'])->groupBy('jury_lane') as $lane => $slots) {
            $slots = $slots->sortBy('start')->values();
            for ($i = 1; $i < $slots->count(); $i++) {
                $this->assertLessThanOrEqual($slots[$i]->start, $slots[$i - 1]->end, "lane {$lane}");
            }
        }

        // Every Explore activity knows its group.
        foreach ($rows as $row) {
            if (preg_match('/^e[12]?_/', $row->code)) {
                $this->assertContains((int) $row->explore_group, [1, 2], $row->code);
            }
        }
    }

    /** The preview marks the Explore columns of each group in its blue. */
    public function test_preview_columns_carry_the_group_colors(): void
    {
        $this->addPreviewTables();
        $plan = GeneratorSchema::plan([self::E], self::E1 + self::E2 + ['e_teams' => 13, 'e_mode' => ExploreMode::DECOUPLED_BOTH->value]);
        PlanGeneratorCore::generate($plan);

        $colors = fn (array $grid) => collect($grid['programs'])->firstWhere('id', self::E)['columns'];

        $teams = collect($colors(app(TeamsPreviewGridService::class)->build($plan)));
        $this->assertSame(array_fill(0, 8, ExploreGroupColor::MORNING), $teams->take(8)->pluck('group_color')->all());
        $this->assertSame(array_fill(0, 5, ExploreGroupColor::AFTERNOON), $teams->slice(8)->pluck('group_color')->values()->all());

        $lanes = collect($colors(app(RolesPreviewGridService::class)->build($plan)))->whereNotNull('group_color');
        $this->assertSame([ExploreGroupColor::MORNING, ExploreGroupColor::MORNING, ExploreGroupColor::AFTERNOON], $lanes->pluck('group_color')->values()->all());
    }

    public function test_one_group_has_no_group_colors(): void
    {
        $this->addPreviewTables();
        $plan = GeneratorSchema::plan([self::E], self::E1 + ['e_teams' => 8, 'e2_teams' => 0, 'e_mode' => ExploreMode::DECOUPLED_MORNING->value]);
        PlanGeneratorCore::generate($plan);

        $teams = collect(app(TeamsPreviewGridService::class)->build($plan)['programs'])->firstWhere('id', self::E)['columns'];
        $this->assertSame([], collect($teams)->whereNotNull('group_color')->all());
    }

    /** The tables the preview reads beside the generator ones. */
    private function addPreviewTables(): void
    {
        foreach ([
            'table_event' => ['event', 'first_program', 'table_number', 'table_name'],
            'room' => ['event', 'name', 'navigation_instruction', 'is_accessible', 'sequence'],
            'room_type_room' => ['event', 'room_type', 'room'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
    }

    /** @return Collection<int, object> */
    private function activities(int $plan): Collection
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)
            ->get(['d.code', 'a.start', 'a.end', 'a.jury_lane', 'a.jury_team', 'a.explore_group']);
    }
}
