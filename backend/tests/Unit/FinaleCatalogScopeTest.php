<?php

namespace Tests\Unit;

use App\Core\MatchPlanCatalogLoader;
use App\Enums\FirstProgram;
use App\Http\Controllers\Api\ParameterController;
use App\Models\MMatch;
use App\Models\MSupportedPlan;
use App\Services\PlanGeneratorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/** Finale rows in the match plan catalog stay invisible to regular events. */
class FinaleCatalogScopeTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('m_supported_plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('teams');
            $table->unsignedInteger('lanes');
            $table->unsignedInteger('tables')->nullable();
            $table->unsignedSmallInteger('game_rounds')->nullable();
            $table->unsignedTinyInteger('alert_level')->nullable();
            $table->string('note')->nullable();
        });
        Schema::create('m_match', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('teams');
            $table->unsignedInteger('lanes');
            $table->unsignedInteger('tables');
            $table->unsignedSmallInteger('game_rounds')->nullable();
            $table->unsignedInteger('round');
            $table->unsignedInteger('match_no');
            $table->unsignedInteger('table_1');
            $table->unsignedInteger('table_2');
            $table->unsignedInteger('table_1_team');
            $table->unsignedInteger('table_2_team');
        });
    }

    private function addFinaleColumn(): void
    {
        foreach (['m_supported_plan', 'm_match'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->boolean('finale')->default(false));
        }
    }

    /** One regular plan (game round 1 has team 1 vs 2) and, with the column, a finale plan (team 3 vs 4). */
    private function seedCatalog(bool $withFinale): void
    {
        $key = ['first_program' => self::C, 'teams' => 16, 'lanes' => 3, 'tables' => 4];
        DB::table('m_supported_plan')->insert($key + ['game_rounds' => 3, 'alert_level' => 0]);
        DB::table('m_match')->insert($key + ['game_rounds' => 3, 'round' => 1, 'match_no' => 1,
            'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2]);
        if ($withFinale) {
            DB::table('m_supported_plan')->insert($key + ['game_rounds' => 3, 'alert_level' => 1, 'finale' => true]);
            DB::table('m_match')->insert($key + ['game_rounds' => 3, 'round' => 1, 'match_no' => 1,
                'table_1' => 1, 'table_2' => 2, 'table_1_team' => 3, 'table_2_team' => 4, 'finale' => true]);
        }
    }

    public function test_regular_readers_ignore_finale_rows(): void
    {
        $this->addFinaleColumn();
        $this->seedCatalog(withFinale: true);

        $this->assertSame(1, MSupportedPlan::query()->count());
        $this->assertSame(0, (int) MSupportedPlan::bestFor(self::C, 16)->alert_level);

        $stored = MMatch::storedPlan(self::C, 16, 3, 4, 3);
        $this->assertCount(1, $stored);
        $this->assertSame(1, $stored->first()->table_1_team);
        $this->assertTrue((new MatchPlanCatalogLoader)->has(FirstProgram::CHALLENGE, 16, 3, 4, 3));

        // The selection gets the regular row, and the finale row marked, once per program.
        $options = collect(app(ParameterController::class)->listLanesOptions()->getData(true));
        $this->assertCount(1, $options->where('finale', false));
        $this->assertSame([3, 8], $options->where('finale', true)->pluck('first_program')->all());
    }

    public function test_finale_reads_its_rows_without_the_scope(): void
    {
        $this->addFinaleColumn();
        $this->seedCatalog(withFinale: true);

        $finale = MMatch::withoutGlobalScope(MMatch::FINALE_SCOPE)->where('finale', true)->get();
        $this->assertCount(1, $finale);
        $this->assertSame(3, $finale->first()->table_1_team);
        $this->assertSame(2, MSupportedPlan::withoutGlobalScope(MSupportedPlan::FINALE_SCOPE)->count());
    }

    public function test_saving_a_regular_plan_leaves_the_finale_plan_alone(): void
    {
        $this->addFinaleColumn();
        $this->seedCatalog(withFinale: true);

        MMatch::query()->forCombination(self::C, 16, 3, 4, 3)->delete();

        $this->assertSame(0, MMatch::query()->count());
        $this->assertSame(1, MMatch::withoutGlobalScope(MMatch::FINALE_SCOPE)->count());
    }

    public function test_without_the_column_everything_reads_as_before(): void
    {
        $this->seedCatalog(withFinale: false);

        $this->assertSame(1, MSupportedPlan::query()->count());
        $this->assertCount(1, MMatch::storedPlan(self::C, 16, 3, 4, 3));

        $check = new ReflectionMethod(PlanGeneratorService::class, 'checkSupportedPlan');
        $this->assertTrue($check->invoke(app(PlanGeneratorService::class), self::C, 16, 3, 4, 3));
    }

    public function test_supported_check_ignores_a_finale_only_combination(): void
    {
        $this->addFinaleColumn();
        DB::table('m_supported_plan')->insert(['first_program' => self::C, 'teams' => 16, 'lanes' => 3,
            'tables' => 4, 'game_rounds' => 4, 'alert_level' => 1, 'finale' => true]);

        $check = new ReflectionMethod(PlanGeneratorService::class, 'checkSupportedPlan');
        $this->assertFalse($check->invoke(app(PlanGeneratorService::class), self::C, 16, 3, 4, 4));
    }
}
