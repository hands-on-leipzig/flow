<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use App\Services\AdminCockpitService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AdminUsageApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Admin usage tests require sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->createSchema();

        // The cockpit row itself is covered by AdminCockpitApiTest.
        $cockpit = Mockery::mock(AdminCockpitService::class)->makePartial();
        $cockpit->shouldReceive('resolveSeasonId')->andReturn(1);
        $cockpit->shouldReceive('payload')->with(1)->andReturn(['season_id' => 1, 'events' => [
            $this->cockpitRow(1, ['programs' => [3], 'publication_level' => 4]),
            $this->cockpitRow(2, ['programs' => [2], 'helferliste_count' => 0, 'publication_level' => 3, 'dots' => ['rooms' => true, 'staffing' => false]]),
            $this->cockpitRow(3, ['programs' => [2], 'generator_last_end' => null, 'publication_level' => null]),
        ]]);
        $this->app->instance(AdminCockpitService::class, $cockpit);

        DB::table('event')->insert([
            ['id' => 1, 'date' => '2026-11-14', 'wifi_ssid' => 'Gast', 'public_team_data_entry' => 1],
            ['id' => 2, 'date' => '2026-11-14', 'wifi_ssid' => ' ', 'public_team_data_entry' => 0],
            ['id' => 3, 'date' => '2026-11-14', 'wifi_ssid' => null, 'public_team_data_entry' => 0],
        ]);
    }

    public function test_only_admins_get_the_numbers(): void
    {
        $this->actingAsFlow(false);
        $this->getJson('/api/admin/usage')->assertForbidden();
        $this->getJson('/api/admin/usage.xlsx')->assertForbidden();
    }

    public function test_planning_state(): void
    {
        DB::table('event_staffing_role')->insert(['id' => 5, 'event' => 1]);
        DB::table('event_staffing_assignment')->insert(['event_staffing_role' => 5]);

        $this->assertSame(1, $this->values(1)['planned']);
        $this->assertSame(1, $this->values(1)['rooms']);
        $this->assertSame(1, $this->values(1)['staffing']);
        $this->assertSame(1, $this->values(1)['public_full']);

        // The staffing dot of event 2 is off, but nobody is assigned.
        $this->assertArrayNotHasKey('staffing', $this->values(2));
        $this->assertArrayNotHasKey('rooms', $this->values(2));
        $this->assertSame(1, $this->values(2)['public_times']);
        $this->assertArrayNotHasKey('public_full', $this->values(2));

        $this->assertArrayNotHasKey('planned', $this->values(3));
    }

    public function test_features_and_downloads_with_breakdown(): void
    {
        foreach (['room_sheets', 'room_sheets', 'orders-shirts', 'excel_rooms', 'powerpoint', 'unknown'] as $kind) {
            DB::table('s_pdf_download')->insert(['event' => 1, 'kind' => $kind]);
        }
        DB::table('stage_presentation')->insert([['id' => 1, 'event' => 1], ['id' => 2, 'event' => 2]]);
        DB::table('stage_presentation_team')->insert([['stage_presentation' => 1, 'team' => 9], ['stage_presentation' => 2, 'team' => null]]);

        DB::table('scor_sheet')->insert([
            ['event' => 1, 'updated_at' => '2026-11-10 10:00:00'],
            ['event' => 1, 'updated_at' => '2026-11-14 10:00:00'],
        ]);

        $values = $this->values(1);
        $this->assertSame(1, $values['score_sheets']);
        $this->assertSame(1, $values['wifi']);
        $this->assertSame(1, $values['team_data']);
        $this->assertSame(3, $values['prints']);
        $this->assertSame(2, $values['room_sheets']);
        $this->assertSame(1, $values['orders-shirts']);
        $this->assertSame(1, $values['excel']);
        $this->assertSame(1, $values['powerpoint']);
        $this->assertSame(1, $values['stage']);
        $this->assertArrayNotHasKey('unknown', $values);
        $this->assertArrayNotHasKey('wifi', $this->values(2));
        $this->assertArrayNotHasKey('stage', $this->values(2));
    }

    public function test_apps_and_displays(): void
    {
        DB::table('s_surface_access')->insert([
            ['event' => 1, 'kind' => 'app_check_in'],
            ['event' => 1, 'kind' => 'app_check_in'],
        ]);
        DB::table('s_display_session')->insert([
            ['event' => 1, 'start' => '2026-11-14 09:00:00', 'last_seen' => '2026-11-14 10:30:00'],
            ['event' => 1, 'start' => '2026-11-14 11:00:00', 'last_seen' => '2026-11-14 11:00:00'],
        ]);

        $this->assertSame(2, $this->values(1)['app_check_in']);
        $this->assertSame(91, $this->values(1)['displays']);
    }

    public function test_public_page_is_counted_by_week_and_the_level_at_that_moment(): void
    {
        DB::table('publication')->insert([
            ['event' => 1, 'level' => 3, 'last_change' => '2026-11-03 12:00:00'],
            ['event' => 1, 'level' => 4, 'last_change' => '2026-11-10 12:00:00'],
            ['event' => 2, 'level' => 4, 'last_change' => '2026-01-01 12:00:00'],
        ]);
        foreach (['2026-11-03 11:59:00', '2026-11-03 12:00:00', '2026-11-08 20:00:00', '2026-11-10 13:00:00', '2026-11-10 14:00:00'] as $time) {
            DB::table('s_one_link_access')->insert(['event' => 1, 'access_date' => substr($time, 0, 10), 'access_time' => $time]);
        }

        $event = $this->event(1);
        $this->assertSame(5, $event['values']['public_page']);
        $this->assertSame([
            ['week' => '2026-11-02', 'level' => 1, 'count' => 1],
            ['week' => '2026-11-02', 'level' => 3, 'count' => 2],
            ['week' => '2026-11-09', 'level' => 4, 'count' => 2],
        ], $event['views']);
    }

    public function test_excel_uses_the_filters(): void
    {
        $this->actingAsFlow(true);
        $response = $this->get('/api/admin/usage.xlsx?programs=2&levels=1,2,3&upcoming=0')->assertOk();

        $file = tempnam(sys_get_temp_dir(), 'usage');
        file_put_contents($file, $response->getContent());
        try {
            $book = IOFactory::load($file);
            $this->assertSame('Veranstaltungen (von 2)', $book->getSheet(0)->getCell('C1')->getValue());
            $this->assertSame('Plan erzeugt', $book->getSheet(0)->getCell('B2')->getValue());
            $this->assertEquals(1, $book->getSheet(0)->getCell('C2')->getValue());
            $this->assertEquals(50, $book->getSheet(0)->getCell('D2')->getValue());
            $this->assertSame('Event 2', $book->getSheet(1)->getCell('C2')->getValue());
        } finally {
            @unlink($file);
        }
    }

    public function test_excel_has_the_same_filters_as_the_cockpit(): void
    {
        $this->actingAsFlow(true);
        $counts = [
            '' => 3,
            '&publication=4' => 1,
            '&publication=1' => 1,
            '&publication=' => 0,
            '&levels=' => 0,
            '&without_plan=1' => 1,
            '&helferliste=empty' => 1,
            '&helferliste=filled' => 2,
        ];
        foreach ($counts as $query => $expected) {
            $file = tempnam(sys_get_temp_dir(), 'usage');
            file_put_contents($file, $this->get("/api/admin/usage.xlsx?programs=2,3{$query}")->assertOk()->getContent());
            try {
                $heading = IOFactory::load($file)->getSheet(0)->getCell('C1')->getValue();
                $this->assertSame("Veranstaltungen (von {$expected})", $heading, $query);
            } finally {
                @unlink($file);
            }
        }
    }

    private function event(int $id): array
    {
        $this->actingAsFlow(true);

        return collect($this->getJson('/api/admin/usage')->assertOk()->json('events'))->firstWhere('event_id', $id);
    }

    private function values(int $id): array
    {
        return $this->event($id)['values'];
    }

    private function actingAsFlow(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $this->actingAs($user);
    }

    private function cockpitRow(int $id, array $over): array
    {
        return [
            'event_id' => $id,
            'regional_partner_id' => 1,
            'regional_partner_name' => 'RP',
            'event_date' => '2026-11-14',
            'event_level' => 1,
            'event_name' => "Event {$id}",
            'programs' => [],
            'dots' => ['rooms' => false, 'staffing' => false],
            'generator_last_end' => '2026-10-01T10:00:00+02:00',
            'param_changes' => ['input' => 1, 'expert' => 2],
            'helferliste_count' => 3,
            'public_helper_search' => false,
            'publication_level' => 1,
            ...$over,
        ];
    }

    private function createSchema(): void
    {
        $tables = [
            'event' => ['date', 'wifi_ssid', 'public_team_data_entry', 'public_volunteer_data_entry'],
            'event_logo' => ['event'],
            'event_media' => ['event'],
            'scor_sheet' => ['event', 'updated_at'],
            'check_in' => ['event', 'status'],
            'event_staffing_role' => ['event'],
            'event_staffing_assignment' => ['event_staffing_role'],
            'stage_presentation' => ['event'],
            'stage_presentation_team' => ['stage_presentation', 'team'],
            's_pdf_download' => ['event', 'kind'],
            's_surface_access' => ['event', 'kind'],
            's_display_session' => ['event', 'start', 'last_seen'],
            's_one_link_access' => ['event', 'access_date', 'access_time'],
            'publication' => ['event', 'level', 'last_change'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::dropIfExists($name);
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) {
                    in_array($column, ['event', 'level', 'team', 'stage_presentation', 'event_staffing_role'], true)
                        ? $table->unsignedInteger($column)->nullable()
                        : $table->string($column)->nullable();
                }
            });
        }
    }
}
