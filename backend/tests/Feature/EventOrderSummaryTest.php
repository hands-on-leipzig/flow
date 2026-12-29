<?php

namespace Tests\Feature;

use App\Export\Orders\OrderSummarySpreadsheetSource;
use App\Export\Spreadsheet\PhpSpreadsheetWriter;
use App\Http\Controllers\Api\DrahtController;
use App\Http\Controllers\Api\EventVolunteerMealOptionController;
use App\Models\Event;
use App\Print\OrderListAssembler;
use App\Print\OrderListTcpdfRenderer;
use App\Support\EventOrderSummary;
use App\Support\TeamMealCounts;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\TeamPhotoConsentSchema;
use Tests\TestCase;

class EventOrderSummaryTest extends TestCase
{
    use TeamPhotoConsentSchema;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Order summary tests require sqlite.');
        }

        $this->createSchema();
        $this->seedBase();
    }

    public function test_people_counts_and_hints(): void
    {
        $people = $this->summary()['people'];

        // Teams 1-3 are known to DRAHT, team 4 is not. The helper who called off is left out.
        $this->assertSame(['teams' => 4, 'helpers' => 4], $people['adults']);
        $this->assertSame(['teams' => 5, 'helpers' => null], $people['children']);
        $this->assertSame(['teams' => 9, 'helpers' => 4], $people['total']);
        $this->assertSame([
            // Team 2 has two children, team 3 none; team 1 has exactly three.
            'teams_with_few_children' => 2,
            'teams_without_people_count' => 1,
            // Cora coaches two teams, Hans coaches (without e-mail) and helps.
            'people_counted_repeatedly' => 2,
            'helpers_without_role' => 3,
        ], $people['hints']);
    }

    public function test_meals_count_answers_and_what_is_missing(): void
    {
        // Team 1 has 4 people and reported 3, team 2 has 4 and reported 6, team 3 never answered.
        TeamMealCounts::replaceForTeam(1, 1, ['standard' => 2, 'vegan' => 1]);
        TeamMealCounts::replaceForTeam(2, 1, ['standard' => 6, 'vegan' => 0]);
        // Left over from a deleted option: not an answer.
        DB::table('event_team_meal_count')->insert(['team' => 3, 'meal_value' => 'fisch', 'count' => 1]);

        $meals = $this->summary()['meals'];

        $this->assertTrue($meals['enabled']);
        $this->assertSame([
            ['key' => 'standard', 'label' => 'Standard', 'teams' => 8, 'helpers' => 1],
            ['key' => 'vegan', 'label' => 'Vegan', 'teams' => 1, 'helpers' => 1],
        ], $meals['rows']);
        $this->assertSame(['teams' => 2, 'helpers' => 2], $meals['missing']);
        $this->assertSame(['teams' => 11, 'helpers' => 4], $meals['total']);
        $this->assertSame(2, $meals['teams_missing']);
        $this->assertSame(2, $meals['surplus']);
    }

    public function test_shirts_need_cut_and_size(): void
    {
        $shirts = $this->summary()['shirts'];
        $rows = array_column($shirts['rows'], null, 'label');

        $this->assertSame(['Männer', 'Frauen'], array_column($shirts['cuts'], 'label'));
        $this->assertSame(['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL'], array_keys($rows));
        $this->assertSame(['maenner' => 0, 'frauen' => 1], $rows['M']['cuts']);
        $this->assertSame(1, array_sum(array_column($shirts['rows'], 'helpers')));
        $this->assertSame(['helpers' => 3], $shirts['missing']);
        $this->assertSame(['cuts' => ['maenner' => 0, 'frauen' => 1], 'helpers' => 4], $shirts['total']);
    }

    public function test_switched_off_blocks_are_empty_and_not_exported(): void
    {
        DB::table('event')->update(['collect_meal' => false, 'volunteer_collect_t_shirt' => false]);
        $summary = $this->summary();

        $this->assertFalse($summary['meals']['enabled']);
        $this->assertSame(['teams' => 0, 'helpers' => 0], $summary['meals']['total']);
        $this->assertFalse($summary['shirts']['enabled']);
        $this->assertSame(['cuts' => ['maenner' => 0, 'frauen' => 0], 'helpers' => 0], $summary['shirts']['total']);

        $this->assertSame(['Personen'], array_column($this->sheets(), 'title'));

        // The file title does not depend on which sheets are left.
        $document = (new OrderSummarySpreadsheetSource(Event::query()->findOrFail(1)))->document();
        $tmp = tempnam(sys_get_temp_dir(), 'flow-xlsx-orders-');
        try {
            file_put_contents($tmp, (new PhpSpreadsheetWriter)->write($document));
            $this->assertStringStartsWith('Bestellungen', IOFactory::load($tmp)->getProperties()->getTitle());
        } finally {
            @unlink($tmp);
        }
    }

    public function test_reading_does_not_store_default_meal_options(): void
    {
        DB::table('event_volunteer_meal_option')->delete();

        $this->assertCount(4, $this->summary()['meals']['rows']);
        $this->assertSame(0, DB::table('event_volunteer_meal_option')->count());
    }

    public function test_export_has_three_sheets_without_names(): void
    {
        $sheets = $this->sheets();

        $this->assertSame(['Personen', 'Essen', 'T-Shirts'], array_column($sheets, 'title'));
        $this->assertSame(['Erwachsene', 4, 4, 8], $sheets[0]->rows[0]);
        $this->assertSame(['Kinder', 5, null, 5], $sheets[0]->rows[1]);
        $this->assertSame(['Rückmeldung fehlt', 9, 2, 11], $sheets[1]->rows[2]);
        $this->assertSame(['Größe', 'Männer', 'Frauen', 'Gesamt'], array_column($sheets[2]->columns, 'label'));
        $this->assertSame(['M', 0, 1, 1], $sheets[2]->rows[2]);
        $this->assertSame(['Rückmeldung fehlt', null, null, 3], $sheets[2]->rows[7]);
        $this->assertSame(['Gesamt', 0, 1, 4], $sheets[2]->rows[8]);

        $text = json_encode(array_map(fn ($sheet) => $sheet->rows, $sheets), JSON_UNESCAPED_UNICODE);
        foreach (['Cora', 'Hans', 'Hilda', 'Team A', '@'] as $personal) {
            $this->assertStringNotContainsString($personal, $text);
        }
    }

    public function test_deleting_a_meal_option_clears_team_counts(): void
    {
        TeamMealCounts::replaceForTeam(1, 1, ['standard' => 3, 'vegan' => 1]);
        DB::table('event_team_meal_count')->insert(['team' => 99, 'meal_value' => 'vegan', 'count' => 5]);
        $controller = app(EventVolunteerMealOptionController::class);
        $event = Event::query()->findOrFail(1);

        $vegan = collect($controller->index($event)->getData(true)['options'])->firstWhere('value', 'vegan');
        // Includes the helper who called off: that stored answer is lost as well.
        $this->assertSame(2, $vegan['usage_count']);
        $this->assertSame(1, $vegan['team_usage_count']);

        $controller->replace(
            Request::create('/', 'PUT', ['options' => [['value' => 'standard', 'label' => 'Standard']]]),
            $event,
        );

        $this->assertSame(['standard' => 3], TeamMealCounts::mapForTeam(1));
        // Another event's team keeps its counts.
        $this->assertSame(['vegan' => 5], TeamMealCounts::mapForTeam(99));
        $this->assertSame(1 + 4 + 1, $this->summary()['meals']['missing']['teams']);
    }

    public function test_routes_are_limited_to_the_own_event(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'events/{event}/orders'));

        $this->assertCount(2, $routes);
        foreach ($routes as $route) {
            $this->assertContains('event.access', $route->gatherMiddleware());
        }
    }

    public function test_meal_list_adds_teams_and_helpers_like_the_screen(): void
    {
        TeamMealCounts::replaceForTeam(1, 1, ['standard' => 2, 'vegan' => 1]);

        $document = app(OrderListAssembler::class)->meals(Event::query()->findOrFail(1));

        $this->assertSame([
            ['label' => 'Standard', 'count' => 3],
            ['label' => 'Vegan', 'count' => 2],
        ], $document['rows']);
        foreach ($this->summary()['meals']['rows'] as $i => $row) {
            $this->assertSame($row['teams'] + $row['helpers'], $document['rows'][$i]['count']);
        }
        $this->assertStringContainsString('Essen', self::pdfText((new OrderListTcpdfRenderer)->render($document, 'Essen')));
    }

    public function test_shirt_list_names_helpers_without_answer_and_leaves_out_cancelled(): void
    {
        $document = app(OrderListAssembler::class)->shirts(Event::query()->findOrFail(1));

        $this->assertSame([
            ['label' => 'Hans Muster', 'text' => 'Frauen M'],
            ['label' => 'Hedi Muster', 'text' => '?'],
            ['label' => 'Hilda Muster', 'text' => '?'],
            ['label' => 'Holger Muster', 'text' => '?'],
        ], $document['rows']);
        $text = self::pdfText((new OrderListTcpdfRenderer)->render($document, 'T-Shirts'));
        $this->assertStringNotContainsString('Heiner', $text);
    }

    public function test_order_list_routes_exist_for_both_lists(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri());

        $this->assertTrue($uris->contains('api/print/{eventId}/orders-meals') || $uris->contains('print/{eventId}/orders-meals'));
        $this->assertTrue($uris->contains('api/print/{eventId}/orders-shirts') || $uris->contains('print/{eventId}/orders-shirts'));
    }

    private static function pdfText(string $pdf): string
    {
        $chunks = [];
        if (preg_match_all('/stream\r?\n(.*)\r?\nendstream/sU', $pdf, $matches)) {
            foreach ($matches[1] as $chunk) {
                $decoded = str_starts_with($chunk, "\x78") ? @gzuncompress($chunk) : false;
                $chunks[] = is_string($decoded) ? $decoded : $chunk;
            }
        }

        return implode("\n", $chunks);
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return EventOrderSummary::forEvent(Event::query()->findOrFail(1));
    }

    /** @return list<\App\Export\Spreadsheet\SpreadsheetSheet> */
    private function sheets(): array
    {
        return (new OrderSummarySpreadsheetSource(Event::query()->findOrFail(1)))->document()->sheets;
    }

    private function seedBase(): void
    {
        foreach ([
            'event', 'm_first_program', 'event_program', 'team', 'event_volunteer_meal_option', 'event_team_meal_count',
            'volunteer_person', 'event_volunteer_roster', 'event_volunteer_roster_detail', 'event_staffing_role',
            'event_staffing_assignment', 'event_team_photo_consent', 'event_team_roster_snapshot',
        ] as $table) {
            DB::table($table)->delete();
        }

        DB::table('event')->insert(['id' => 1, 'name' => 'Test', 'regional_partner' => 1, 'date' => '2027-01-16']);
        DB::table('m_first_program')->insert(['id' => 1, 'name' => 'EXPLORE', 'sequence' => 1]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => 1, 'draht_id' => 500]);
        foreach ([[1, 1, 'Team A'], [2, 1, 'Team B'], [3, 1, 'Team C'], [4, 1, 'Team D'], [99, 2, 'Fremd']] as [$id, $event, $name]) {
            DB::table('team')->insert([
                'id' => $id, 'event' => $event, 'first_program' => 1, 'name' => $name, 'team_number_hot' => 10 * $id,
            ]);
        }
        foreach (['standard' => 'Standard', 'vegan' => 'Vegan'] as $value => $label) {
            DB::table('event_volunteer_meal_option')->insert(['event' => 1, 'value' => $value, 'label' => $label]);
        }

        foreach ([
            [1, 'Hans', null, null, ['meal' => 'standard', 't_shirt_cut' => 'frauen', 't_shirt_size' => 'M']],
            [2, 'Hilda', 'hilda@example.org', null, ['meal' => 'vegan']],
            [3, 'Holger', 'holger@example.org', null, null],
            [4, 'Hedi', 'hedi@example.org', null, ['meal' => 'fisch']],
            [5, 'Heiner', 'heiner@example.org', '2026-12-01', ['meal' => 'vegan', 't_shirt_cut' => 'maenner', 't_shirt_size' => 'L']],
        ] as [$id, $name, $email, $cancelled, $detail]) {
            DB::table('volunteer_person')->insert([
                'id' => $id, 'regional_partner' => 1, 'first_name' => $name, 'last_name' => 'Muster', 'email' => $email,
            ]);
            DB::table('event_volunteer_roster')->insert([
                'id' => $id, 'event' => 1, 'volunteer_person' => $id, 'cancelled_at' => $cancelled,
            ]);
            if ($detail !== null) {
                DB::table('event_volunteer_roster_detail')->insert(['event_volunteer_roster' => $id] + $detail);
            }
        }
        DB::table('event_staffing_role')->insert(['id' => 1, 'event' => 1, 'label' => 'Laufhilfe']);
        DB::table('event_staffing_assignment')->insert(['event_staffing_role' => 1, 'volunteer_person' => 1]);

        $child = fn (string $name) => ['firstname' => $name, 'name' => 'Kind', 'birthday' => '2015-05-05'];
        $cora = ['firstname' => 'Cora', 'name' => 'Coach', 'email' => 'Cora@example.org'];
        $draht = Mockery::mock(DrahtController::class);
        $draht->shouldReceive('getPeople')->andReturnUsing(fn () => response()->json([
            'total_players' => 5,
            'total_coaches' => 4,
            '10' => ['coaches' => [$cora], 'players' => [$child('A'), $child('B'), $child('C')]],
            '20' => [
                'coaches' => [
                    ['firstname' => 'Cora', 'name' => 'Coach', 'email' => 'cora@example.org'],
                    ['firstname' => 'Hans', 'name' => 'Muster', 'email' => ''],
                ],
                'players' => [$child('D'), $child('E')],
            ],
            '30' => ['coaches' => [['firstname' => 'Carl', 'name' => 'Coach', 'email' => 'carl@example.org']], 'players' => []],
        ]));
        $this->app->instance(DrahtController::class, $draht);
    }

    private function createSchema(): void
    {
        $this->createPhotoConsentTables();
        $tables = [
            'event' => [
                'name' => 'string', 'slug' => 'string', 'regional_partner' => 'unsignedInteger', 'level' => 'unsignedInteger',
                'season' => 'unsignedInteger', 'date' => 'date', 'days' => 'unsignedInteger', 'collect_meal' => 'boolean',
                'volunteer_collect_t_shirt' => 'boolean',
            ],
            'm_first_program' => ['name' => 'string', 'sequence' => 'unsignedInteger'],
            'event_program' => ['event' => 'unsignedInteger', 'first_program' => 'unsignedInteger', 'draht_id' => 'unsignedInteger'],
            'team' => [
                'event' => 'unsignedInteger', 'first_program' => 'unsignedInteger', 'name' => 'string',
                'team_number_hot' => 'unsignedInteger',
            ],
            'event_volunteer_meal_option' => [
                'event' => 'unsignedInteger', 'value' => 'string', 'label' => 'string', 'sequence' => 'unsignedInteger',
                'created_at' => 'timestamp', 'updated_at' => 'timestamp',
            ],
            'event_team_meal_count' => [
                'team' => 'unsignedInteger', 'meal_value' => 'string', 'count' => 'unsignedInteger', 'updated_at' => 'timestamp',
            ],
            'volunteer_person' => [
                'regional_partner' => 'unsignedInteger', 'first_name' => 'string', 'last_name' => 'string', 'email' => 'string',
            ],
            'event_volunteer_roster' => [
                'event' => 'unsignedInteger', 'volunteer_person' => 'unsignedInteger', 'cancelled_at' => 'timestamp',
            ],
            'event_volunteer_roster_detail' => [
                'event_volunteer_roster' => 'unsignedInteger', 't_shirt_cut' => 'string', 't_shirt_size' => 'string',
                'meal' => 'string', 'updated_at' => 'timestamp',
            ],
            'm_role' => ['name' => 'string', 'first_program' => 'unsignedInteger', 'sequence' => 'unsignedInteger'],
            'event_staffing_role' => [
                'event' => 'unsignedInteger', 'm_role' => 'unsignedInteger', 'label' => 'string', 'group_label' => 'string',
                'sequence' => 'unsignedInteger', 'min' => 'unsignedInteger', 'best' => 'unsignedInteger',
                'surplus' => 'boolean', 'ui_description' => 'text',
            ],
            'event_staffing_group' => [
                'event_staffing_role' => 'unsignedInteger', 'group_index' => 'unsignedInteger', 'surplus' => 'boolean',
            ],
            'event_staffing_assignment' => [
                'event_staffing_role' => 'unsignedInteger', 'event_staffing_group' => 'unsignedInteger',
                'volunteer_person' => 'unsignedInteger',
            ],
        ];
        foreach ($tables as $table => $columns) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, fn (Blueprint $blueprint) => $blueprint->increments('id'));
            }
            foreach ($columns as $column => $type) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->{$type}($column)->nullable());
                }
            }
        }
    }
}
