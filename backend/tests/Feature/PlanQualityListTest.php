<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PlanQualityListTest extends TestCase
{
    private const TABLES = ['q_plan', 'plan_param_value', 'm_parameter', 'plan', 'event_program', 'm_first_program', 'event', 'regional_partner', 'm_season'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }
        $this->createSchema();

        DB::table('regional_partner')->insert([['id' => 1, 'name' => 'Chur'], ['id' => 2, 'name' => 'QPlan RP']]);
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1],
            ['id' => 3, 'name' => 'CHALLENGE', 'display_name' => 'Challenge', 'sequence' => 3],
            ['id' => 8, 'name' => 'FUTURE_8', 'display_name' => 'Future 8+', 'sequence' => 2],
        ]);
        DB::table('m_parameter')->insert([['id' => 1, 'name' => 'c_teams', 'value' => '8'], ['id' => 2, 'name' => 'f8_teams', 'value' => '0']]);
        foreach ([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 2] as $id => $partner) {
            DB::table('event')->insert(['id' => $id, 'name' => "Ort {$id}", 'level' => 1, 'date' => "2027-01-0{$id}", 'season' => 1, 'regional_partner' => $partner]);
        }
        foreach ([[1, 2], [1, 3], [1, 8], [2, 2], [3, 3], [4, 3], [4, 8], [5, 3]] as [$event, $program]) {
            DB::table('event_program')->insert(['event' => $event, 'first_program' => $program]);
        }
        // Event 1 has an older plan, event 3 none, event 4 no Future teams.
        DB::table('plan')->insert([
            ['id' => 9, 'event' => 1, 'last_change' => '2026-12-01 10:00:00'],
            ['id' => 10, 'event' => 1, 'last_change' => '2026-12-10 10:00:00'],
            ['id' => 20, 'event' => 2, 'last_change' => null],
            ['id' => 40, 'event' => 4, 'last_change' => '2026-12-10 10:00:00'],
            ['id' => 50, 'event' => 5, 'last_change' => null],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 10, 'parameter' => 2, 'set_value' => '5'],
            ['plan' => 20, 'parameter' => 2, 'set_value' => '5'],
        ]);
        $this->qPlan(10, 3, '2026-12-11 10:00:00', 4);
        $this->qPlan(10, 3, '2026-12-12 10:00:00', 7);
        $this->qPlan(10, 3, '2026-12-13 10:00:00', 1, false);
        $this->qPlan(40, 3, '2026-12-09 10:00:00', 8);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_one_row_per_planned_program_with_the_latest_result(): void
    {
        $before = DB::table('plan_param_value')->get();
        DB::enableQueryLog();
        $events = $this->getJson('/api/admin/plan-quality/events?season=1')->assertOk()->json('events');
        $this->assertLessThan(10, count(DB::getQueryLog()));

        $this->assertSame([1, 4], array_column($events, 'event_id'));
        $this->assertSame(10, $events[0]['plan_id']);
        $this->assertSame(['Future 8+', 'Challenge'], array_column($events[0]['programs'], 'label'));
        $this->assertSame([true, false], array_column($events[0]['programs'], 'stale'));
        $this->assertSame('missing', $events[0]['programs'][0]['stale_reason']);
        $this->assertSame(7, $events[0]['programs'][1]['q_plan']['q1_ok_count']);
        $this->assertSame([3], array_column($events[1]['programs'], 'first_program'));
        $this->assertSame('plan_changed', $events[1]['programs'][0]['stale_reason']);
        $this->assertEquals($before, DB::table('plan_param_value')->get(), 'Opening the list changes nothing.');
    }

    public function test_excel_has_the_requested_rows_in_their_order(): void
    {
        $this->qPlan(10, 8, '2026-12-09 10:00:00', 5);
        $response = $this->get('/api/admin/plan-quality/events.xlsx?season=1&rows=4_3,1_3,1_8,2_2,x')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'plan-quality-');
        file_put_contents($file, $response->getContent());
        try {
            $rows = IOFactory::load($file)->getSheet(0)->toArray();
        } finally {
            unlink($file);
        }

        $column = static fn (string $label) => array_slice(array_column($rows, array_search($label, $rows[0], true)), 1, 4);
        $this->assertSame(['Challenge', 'Challenge', 'Future 8+'], array_values(array_filter($column('Programm'))));
        $this->assertSame(['Veraltet', 'Aktuell', 'Veraltet'], array_values(array_filter($column('Stand'))));
        $this->assertEquals([8, 7, 5], array_values(array_filter($column('Transfer ok'))));
        $this->assertSame(['–', '–', 'G'], array_values(array_filter($column('Allianzgespräch'))));
        $this->assertSame(['An', 'An', '–'], array_values(array_filter($column('Robot-Check'))));
    }

    private function qPlan(int $plan, int $program, string $changed, int $transfer, bool $calculated = true): void
    {
        DB::table('q_plan')->insert([
            'plan' => $plan, 'first_program' => $program, 'last_change' => $changed, 'calculated' => $calculated,
            'c_teams' => 8, 'j_lanes' => 2, 'r_tables' => 2, 'j_rounds' => 4, 'r_asym' => false, 'r_robot_check' => true,
            'q1_ok_count' => $transfer, 'q2_ok_count' => 8, 'q2_score_avg' => 100, 'q3_ok_count' => 8, 'q3_score_avg' => 100,
            'q4_ok_count' => 8, 'q5_idle_avg' => 3.5, 'q5_idle_stddev' => 1.2, 'q6_duration' => 300, 'evaluation_status' => 'ok',
        ]);
    }

    private function createSchema(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $columns = [
            'm_season' => ['name'],
            'regional_partner' => ['name'],
            'event' => ['name', 'level:int', 'date', 'season:int', 'regional_partner:int'],
            'm_first_program' => ['name', 'display_name', 'sequence:int'],
            'event_program' => ['event:int', 'first_program:int'],
            'plan' => ['event:int', 'last_change'],
            'm_parameter' => ['name', 'value'],
            'plan_param_value' => ['plan:int', 'parameter:int', 'set_value'],
            'q_plan' => [
                'plan:int', 'first_program:int', 'last_change', 'calculated:int', 'c_teams:int', 'j_lanes:int', 'r_tables:int',
                'j_rounds:int', 'r_asym:int', 'r_robot_check:int', 'q1_ok_count:int', 'q2_ok_count:int', 'q2_score_avg:float',
                'q3_ok_count:int', 'q3_score_avg:float', 'q4_ok_count:int', 'q5_idle_avg:float', 'q5_idle_stddev:float',
                'q6_duration:int', 'evaluation_status',
            ],
        ];
        foreach ($columns as $table => $definitions) {
            Schema::create($table, function (Blueprint $t) use ($definitions) {
                $t->increments('id');
                foreach ($definitions as $definition) {
                    [$name, $type] = explode(':', $definition.':string');
                    match ($type) {
                        'int' => $t->integer($name)->nullable(),
                        'float' => $t->float($name)->nullable(),
                        default => $t->string($name)->nullable(),
                    };
                }
            });
        }
    }
}
