<?php

namespace Tests\Unit;

use App\Services\ActivityFetcherService;
use App\Services\PublicPlanService;
use App\Services\RoleFetcherService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class PublicPlanServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('PublicPlanService tests require sqlite.');
        }

        $this->createSchema();
        $this->seedPlan();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_roles_omits_public_plan_zero(): void
    {
        $this->bindRoles([
            $this->roleRow(4, publicPlan: 1, name: 'Juror:in'),
            $this->roleRow(33, publicPlan: 0, name: 'DJ'),
            $this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $ids = collect($payload['roles'])->pluck('id')->all();

        $this->assertSame([4, 14], $ids);
    }

    public function test_lane_option_labels_use_group_label(): void
    {
        $this->bindRoles([
            $this->roleRow(
                4,
                publicPlan: 1,
                name: 'Juror:in',
                groupLabel: 'Jury-Gruppe',
                differentiationParameter: 'lane',
            ),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $labels = collect($payload['roles'][0]['options'])->pluck('label')->all();

        $this->assertSame('Jury-Gruppe', $payload['roles'][0]['group_label']);
        $this->assertSame(['Jury-Gruppe 1', 'Jury-Gruppe 2', 'Jury-Gruppe 3'], $labels);
    }

    /** @return array<string, array{int, ?string}> */
    public static function exploreModes(): array
    {
        return [
            'decoupled, both' => [5, true],
            'hybrid, both' => [8, true],
            'one group (afternoon)' => [4, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exploreModes')]
    public function test_explore_teams_and_lanes_are_split_by_half_day_with_two_groups(int $mode, bool $split): void
    {
        DB::table('m_first_program')->insert([
            'id' => 2, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'sequence' => 1,
            'color_hex' => '00a651', 'logo_stem' => 'fll_explore', 'logo_white' => 'explore.png',
        ]);
        DB::table('event_program')->insert(['id' => 5, 'event' => 1, 'first_program' => 2]);
        foreach (['e_mode' => $mode, 'e_teams' => 13, 'e1_teams' => 8, 'e2_teams' => 5, 'e1_lanes' => 2, 'e2_lanes' => 1] as $name => $value) {
            $id = 300 + (int) DB::table('m_parameter')->where('id', '>=', 300)->count();
            DB::table('m_parameter')->insert(['id' => $id, 'name' => $name, 'type' => 'integer', 'value' => '0', 'first_program' => 2]);
            DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => $id, 'set_value' => (string) $value]);
        }
        $this->bindRoles([
            $this->roleRow(8, publicPlan: 1, name: 'Team', differentiationParameter: 'team', firstProgram: 2),
            $this->roleRow(9, publicPlan: 1, name: 'Gutachter:in', differentiationParameter: 'lane', firstProgram: 2),
        ]);

        $roles = collect(app(PublicPlanService::class)->getRoles(1)['roles'])->keyBy('id');
        $sections = fn (int $role): array => collect($roles[$role]['options'])->pluck('section', 'value')->all();

        if (! $split) {
            $this->assertSame([], array_filter($sections(8)));
            $this->assertSame([], array_filter($sections(9)));

            return;
        }
        $teams = $sections(8);
        $this->assertCount(13, $teams);
        $this->assertSame('Vormittag', $teams[1]);
        $this->assertSame('Vormittag', $teams[8]);
        $this->assertSame('Nachmittag', $teams[9]);
        $this->assertSame('Nachmittag', $teams[13]);
        $this->assertSame([1 => 'Vormittag', 2 => 'Vormittag', 3 => 'Nachmittag'], $sections(9));
    }

    public function test_get_roles_lists_practice_rooms_and_leaves_out_programs_with_a_table_without_room(): void
    {
        $this->bindRoles([$this->roleRow(4, publicPlan: 1, name: 'Juror:in')]);
        $room = fn (string $name, ?string $nav, ?int $accessible): object => (object) [
            'id' => 1, 'name' => $name, 'navigation' => $nav, 'accessible' => $accessible,
        ];
        $this->app->instance(\App\Services\PracticeTables::class, new class($room) extends \App\Services\PracticeTables
        {
            public function __construct(private \Closure $room) {}

            public function roomsByProgram(int $planId): array
            {
                return [
                    3 => ['label' => 'Übungstische', 'rooms' => [($this->room)('A1.12', ' Links ', 0), ($this->room)('Aula', '', null)]],
                    2 => ['label' => 'Übungsmatten', 'rooms' => [($this->room)('Flur', null, 1), null]],
                ];
            }
        });

        $payload = app(PublicPlanService::class)->getRoles(1);

        $this->assertSame([3], array_keys($payload['practice_rooms']));
        $this->assertSame('Übungstische', $payload['practice_rooms'][3]['label']);
        $this->assertSame([
            ['name' => 'A1.12', 'navigation' => 'Links', 'accessible' => false],
            ['name' => 'Aula', 'navigation' => null, 'accessible' => true],
        ], $payload['practice_rooms'][3]['rooms']);
    }

    public function test_get_roles_includes_programs_and_catalog_identity(): void
    {
        $this->bindRoles([
            $this->roleRow(4, publicPlan: 1, name: 'Juror:in'),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);

        $this->assertSame('Challenge Event Test Event', $payload['event_name']);
        $this->assertSame('Challenge Event Test Event', $payload['title_short']);
        $this->assertSame([
            [
                'id' => 3,
                'display_name' => 'Challenge',
                'official_name' => 'Challenge',
                'sequence' => 2,
                'logo_stem' => 'fll_challenge',
                'logo_white' => 'challenge.png',
                'color_hex' => 'ed1c24',
            ],
        ], $payload['programs']);
        $this->assertSame(2, $payload['roles'][0]['first_program_sequence']);
        $this->assertSame('Challenge', $payload['roles'][0]['first_program_display_name']);
        $this->assertSame(1, $payload['publication_level']);
        $this->assertNull($payload['qrcode']);
        $this->assertNull($payload['wifi_qrcode']);
    }

    public function test_get_roles_includes_qr_fields_when_wifi_ssid_is_set(): void
    {
        $this->bindRoles([
            $this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null),
        ]);
        DB::table('event')->where('id', 1)->update([
            'qrcode' => 'cXJpbWFnZQ==',
            'wifi_ssid' => 'FLL',
            'wifi_qrcode' => 'd2lmaWltYWdl',
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);

        $this->assertSame('cXJpbWFnZQ==', $payload['qrcode']);
        $this->assertSame('d2lmaWltYWdl', $payload['wifi_qrcode']);
    }

    public function test_get_roles_uses_latest_publication_level(): void
    {
        $this->bindRoles([
            $this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null),
        ]);
        DB::table('publication')->insert([
            ['id' => 1, 'event' => 1, 'level' => 3, 'last_change' => '2026-01-01 10:00:00'],
            ['id' => 2, 'event' => 1, 'level' => 4, 'last_change' => '2026-01-02 10:00:00'],
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);

        $this->assertSame(4, $payload['publication_level']);
    }

    public function test_get_roles_has_the_wifi_for_guests_and_the_public_link(): void
    {
        $this->bindRoles([$this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null)]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $this->assertNull($payload['wifi']);
        $this->assertNull($payload['public_link']);

        DB::table('event')->where('id', 1)->update([
            'wifi_ssid' => 'FLL',
            'wifi_password' => 'geheim',
            'wifi_instruction' => 'Bitte bestätigen',
            'wifi_qrcode' => 'd2lmaWltYWdl',
            'link' => 'https://example.test/finale',
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $this->assertSame([
            'ssid' => 'FLL',
            'password' => 'geheim',
            'instruction' => 'Bitte bestätigen',
            'qrcode' => 'data:image/png;base64,d2lmaWltYWdl',
        ], $payload['wifi']);
        $this->assertSame('https://example.test/finale', $payload['public_link']);
    }

    public function test_get_roles_omits_wifi_qr_without_ssid(): void
    {
        $this->bindRoles([
            $this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null),
        ]);
        DB::table('event')->where('id', 1)->update([
            'wifi_ssid' => '',
            'wifi_qrcode' => 'd2lmaWltYWdl',
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);

        $this->assertNull($payload['wifi_qrcode']);
    }

    public function test_team_option_labels_use_name_and_draht_id(): void
    {
        $this->attachFuture8(teams: 2);
        DB::table('team')->insert([
            'id' => 1,
            'event' => 1,
            'first_program' => 8,
            'name' => 'Robo',
            'location' => 'Leipzig',
            'organization' => 'Gymnasium Mockau',
            'team_number_hot' => 42,
        ]);
        DB::table('room')->insert([
            'id' => 1,
            'name' => 'A2.04',
            'navigation_instruction' => '2. Etage rechts',
            'is_accessible' => 0,
        ]);
        DB::table('team_plan')->insert([
            'id' => 1,
            'plan' => 1,
            'team' => 1,
            'team_number_plan' => 1,
            'room' => 1,
            'noshow' => 0,
        ]);

        $this->bindRoles([
            $this->roleRow(
                21,
                publicPlan: 1,
                name: 'Team',
                differentiationParameter: 'team',
                firstProgram: 8,
            ),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $options = $payload['roles'][0]['options'];

        $this->assertSame(['Robo (42)', 'T02 (Noch nicht angemeldet)'], collect($options)->pluck('label')->all());
        $this->assertSame('Gymnasium Mockau', $options[0]['organization']);
        $this->assertSame('Leipzig', $options[0]['location']);
        $this->assertSame([
            'name' => 'A2.04',
            'navigation' => '2. Etage rechts',
            'accessible' => false,
        ], $options[0]['room']);
        $this->assertNull($options[1]['organization']);
        $this->assertNull($options[1]['location']);
        $this->assertNull($options[1]['room']);
    }

    public function test_table_option_labels_use_helper_not_group_label(): void
    {
        $this->attachFuture8(fields: 1);
        $this->bindRoles([
            $this->roleRow(
                23,
                publicPlan: 1,
                name: 'Schiedsrichter:in',
                groupLabel: 'Game Feld',
                differentiationParameter: 'table',
                firstProgram: 8,
            ),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $labels = collect($payload['roles'][0]['options'])->pluck('label')->all();

        $this->assertSame(['Matte rot'], $labels);
    }

    public function test_table_option_labels_prefer_custom_names(): void
    {
        $this->attachFuture8(fields: 1);
        DB::table('table_event')->insert([
            'id' => 1,
            'event' => 1,
            'first_program' => 8,
            'table_number' => 1,
            'table_name' => 'Rot',
        ]);
        $this->bindRoles([
            $this->roleRow(
                23,
                publicPlan: 1,
                name: 'Schiedsrichter:in',
                groupLabel: 'Game Feld',
                differentiationParameter: 'table',
                firstProgram: 8,
            ),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $labels = collect($payload['roles'][0]['options'])->pluck('label')->all();

        $this->assertSame(['Rot'], $labels);
    }

    public function test_get_schedule_activity_name_uses_atd_name_not_preview(): void
    {
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            (object) [
                'activity_id' => 10,
                'activity_group_id' => 1,
                'start_time' => '2026-03-15 11:00:00',
                'end_time' => '2026-03-15 11:50:00',
                'activity_name' => 'Mit Team',
                'activity_atd_name' => 'Jurygespräch',
                'activity_type_detail_id' => 17,
                'activity_type_code' => 'j_with_team',
                'activity_presence' => 'punctual',
                'activity_first_program_id' => 3,
                'activity_first_program_name' => 'Challenge',
                'activity_description' => null,
                'group_atd_name' => 'Jurybewertung',
                'group_first_program_id' => 3,
                'group_first_program_name' => 'Challenge',
                'group_description' => null,
                'group_activity_type_code' => 'j_judging',
                'group_presence' => 'punctual',
                'lane' => 1,
                'team' => 1,
                'table_1' => null,
                'table_1_name' => null,
                'table_1_team' => null,
                'table_2' => null,
                'table_2_name' => null,
                'table_2_team' => null,
                'program_name' => 'Challenge',
                'jury_team_name' => 'Capricorns',
                'table_1_team_name' => null,
                'table_2_team_name' => null,
                'room_type_id' => null,
                'room_type_name' => null,
                'room_id' => null,
                'room_name' => 'A2.04',
                'room_navigation' => '2. Etage rechts',
                'room_is_accessible' => 0,
                'extra_block_id' => 7,
                'extra_block_type' => 'free',
            ],
        ]));
        $this->app->instance(ActivityFetcherService::class, $fetcher);

        $payload = app(PublicPlanService::class)->getSchedule(1, [
            'role' => 3,
            'expired' => 'yes',
        ]);

        $this->assertSame(
            'Jurygespräch',
            $payload['groups'][0]['activities'][0]['activity_name'],
        );
        $this->assertSame('A2.04', $payload['groups'][0]['activities'][0]['room']['room_name']);
        $this->assertSame('2. Etage rechts', $payload['groups'][0]['activities'][0]['room']['navigation']);
        $this->assertFalse($payload['groups'][0]['activities'][0]['room']['accessible']);
        $this->assertSame(7, $payload['groups'][0]['activities'][0]['extra_block_id']);
        $this->assertSame('free', $payload['groups'][0]['activities'][0]['extra_block_type']);
    }

    public function test_get_schedule_keeps_the_future_day_one_activity_for_its_team_only(): void
    {
        $row = (object) [
            'activity_id' => 10, 'activity_group_id' => 1,
            'start_time' => '2026-03-15 12:30:00', 'end_time' => '2026-03-15 13:25:00',
            'activity_name' => 'Future-Aktion', 'activity_atd_name' => 'Future-Aktion',
            'activity_type_detail_id' => 97, 'activity_type_code' => 'f8_d1_with_team',
            'activity_presence' => 'punctual', 'activity_first_program_id' => 8, 'activity_first_program_name' => 'Future 8+',
            'activity_description' => null,
            'group_atd_name' => 'Future-Aktion', 'group_first_program_id' => 8, 'group_first_program_name' => 'Future 8+',
            'group_description' => null, 'group_activity_type_code' => 'f8_d1_package', 'group_presence' => 'punctual',
            'lane' => 1, 'team' => 1,
            'table_1' => null, 'table_1_name' => null, 'table_1_team' => null,
            'table_2' => null, 'table_2_name' => null, 'table_2_team' => null,
            'program_name' => 'Future 8+', 'jury_team_name' => null, 'table_1_team_name' => null, 'table_2_team_name' => null,
            'room_type_id' => null, 'room_type_name' => null, 'room_id' => null, 'room_name' => null,
            'room_navigation' => null, 'room_is_accessible' => 0, 'extra_block_id' => null, 'extra_block_type' => null,
        ];
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->andReturn(collect([$row]));
        $this->app->instance(ActivityFetcherService::class, $fetcher);

        $service = app(PublicPlanService::class);

        $this->assertCount(1, $service->getSchedule(1, ['role' => 21, 'team' => 1, 'expired' => 'yes'])['groups']);
        $this->assertCount(0, $service->getSchedule(1, ['role' => 21, 'team' => 2, 'expired' => 'yes'])['groups']);
    }

    public function test_get_schedule_keeps_only_this_future_teams_matches(): void
    {
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->once()->andReturn(collect([
            $this->futureScheduleRow(
                activityId: 1,
                groupId: 10,
                code: 'f8_opening',
                atdId: 73,
                groupCode: 'f8_opening',
                start: '08:00:00',
                name: 'Eröffnung Future 8+',
            ),
            $this->futureScheduleRow(
                activityId: 2,
                groupId: 11,
                code: 'f8_r_match',
                atdId: 74,
                groupCode: 'f8_round_1',
                start: '09:00:00',
                name: 'Game Match',
                table1Team: 1,
                table2Team: 2,
            ),
            $this->futureScheduleRow(
                activityId: 3,
                groupId: 11,
                code: 'f8_r_match',
                atdId: 74,
                groupCode: 'f8_round_1',
                start: '09:10:00',
                name: 'Game Match',
                table1Team: 3,
                table2Team: 4,
            ),
            $this->futureScheduleRow(
                activityId: 4,
                groupId: 12,
                code: 'f8_r_alliance',
                atdId: 90,
                groupCode: 'f8_round_1',
                start: '08:50:00',
                name: 'Allianz-Gespräch',
                table1Team: 1,
                table2Team: 2,
            ),
            $this->futureScheduleRow(
                activityId: 5,
                groupId: 12,
                code: 'f8_r_alliance',
                atdId: 90,
                groupCode: 'f8_round_1',
                start: '09:00:00',
                name: 'Allianz-Gespräch',
                table1Team: 3,
                table2Team: 4,
            ),
        ]));
        $this->app->instance(ActivityFetcherService::class, $fetcher);

        $payload = app(PublicPlanService::class)->getSchedule(1, [
            'role' => 21,
            'team' => 1,
            'expired' => 'yes',
        ]);

        $ids = collect($payload['groups'])->flatMap(
            fn (array $group) => collect($group['activities'])->pluck('activity_id')
        )->values()->all();

        // Groups in time order: the alliance talk at 08:50 comes before the match at 09:00.
        $this->assertSame([1, 4, 2], $ids);
    }

    public function test_get_schedule_upcoming_before_event_keeps_everything_on_real_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 08:30', 'Europe/Berlin'));

        $this->assertSame([1, 2], $this->upcomingIds([], false));
        $this->assertSame([2], $this->upcomingIds([], true));
    }

    public function test_get_schedule_upcoming_after_event_is_empty_on_real_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-20 08:30', 'Europe/Berlin'));

        $this->assertSame([], $this->upcomingIds([], false));
    }

    public function test_get_schedule_explicit_now_wins_over_real_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 08:30', 'Europe/Berlin'));

        $this->assertSame([2], $this->upcomingIds(['now' => '2026-03-15 08:30'], false));
    }

    public function test_get_roles_includes_team_even_when_role_fetcher_omits_it(): void
    {
        $this->attachFuture8(teams: 2);
        DB::table('m_role')->insert([
            'id' => 21,
            'name' => 'Team',
            'name_short' => 'F8 T',
            'sequence' => 2,
            'first_program' => 8,
            'differentiation_parameter' => 'team',
            'preview_matrix' => 1,
            'pdf_export' => 1,
            'public_plan' => 1,
            'staffable' => 0,
            'group_label' => null,
        ]);

        $this->bindRoles([
            $this->roleRow(14, publicPlan: 1, name: 'Publikum', differentiationParameter: null),
        ]);

        $payload = app(PublicPlanService::class)->getRoles(1);
        $byId = collect($payload['roles'])->keyBy('id');

        $this->assertTrue($byId->has(14));
        $this->assertTrue($byId->has(21));
        $this->assertSame('team', $byId[21]['differentiation_parameter']);
        $this->assertSame(
            ['T01 (Noch nicht angemeldet)', 'T02 (Noch nicht angemeldet)'],
            collect($byId[21]['options'])->pluck('label')->all(),
        );
    }

    public function test_get_lane_meetings_first_with_team_only(): void
    {
        $this->seedLaneMeetingCatalog();
        DB::table('team')->insert([
            [
                'id' => 1,
                'event' => 1,
                'first_program' => 3,
                'name' => 'Capricorns',
                'location' => null,
                'team_number_hot' => 12,
            ],
            [
                'id' => 2,
                'event' => 1,
                'first_program' => 3,
                'name' => 'NoHot',
                'location' => null,
                'team_number_hot' => null,
            ],
        ]);
        DB::table('team_plan')->insert([
            ['id' => 1, 'plan' => 1, 'team' => 1, 'team_number_plan' => 1, 'noshow' => 0],
            ['id' => 2, 'plan' => 1, 'team' => 2, 'team_number_plan' => 4, 'noshow' => 0],
        ]);
        DB::table('activity_group')->insert([
            ['id' => 1, 'activity_type_detail' => 17, 'plan' => 1],
            ['id' => 2, 'activity_type_detail' => 18, 'plan' => 1],
            ['id' => 3, 'activity_type_detail' => 1, 'plan' => 1],
        ]);
        DB::table('activity')->insert([
            $this->activityRow(1, 2, 18, '2026-03-15 08:00:00', lane: 1, team: 3),
            $this->activityRow(2, 1, 17, '2026-03-15 08:30:00', lane: 1, team: null),
            $this->activityRow(3, 1, 17, '2026-03-15 08:00:00', lane: 2, team: 1),
            $this->activityRow(4, 3, 1, '2026-03-15 08:15:00', lane: 1, team: 9),
            $this->activityRow(5, 1, 17, '2026-03-15 09:00:00', lane: 1, team: 1),
            $this->activityRow(6, 1, 17, '2026-03-15 10:00:00', lane: 1, team: 2),
            $this->activityRow(7, 1, 17, '2026-03-15 11:00:00', lane: 1, team: 1),
            $this->activityRow(8, 1, 17, '2026-03-15 10:30:00', lane: 1, team: 4),
        ]);

        $payload = app(PublicPlanService::class)->getLaneMeetings(1, 3, 1);

        $this->assertSame(1, $payload['plan_id']);
        $this->assertSame(3, $payload['program']);
        $this->assertSame(1, $payload['lane']);
        $this->assertSame([
            [
                'start_time' => '2026-03-15 09:00:00',
                'team' => 1,
                'label' => 'Capricorns (12)',
            ],
            [
                'start_time' => '2026-03-15 10:00:00',
                'team' => 2,
                'label' => 'T02 (Noch nicht angemeldet)',
            ],
            [
                'start_time' => '2026-03-15 10:30:00',
                'team' => 4,
                'label' => 'NoHot',
            ],
        ], $payload['meetings']);
    }

    public function test_get_table_matches_lists_every_match_on_that_table(): void
    {
        $this->seedTableMatchCatalog();
        DB::table('team')->insert([
            [
                'id' => 1,
                'event' => 1,
                'first_program' => 3,
                'name' => 'Capricorns',
                'location' => null,
                'team_number_hot' => 12,
            ],
            [
                'id' => 2,
                'event' => 1,
                'first_program' => 3,
                'name' => 'SideTwo',
                'location' => null,
                'team_number_hot' => 7,
            ],
        ]);
        DB::table('team_plan')->insert([
            ['id' => 1, 'plan' => 1, 'team' => 1, 'team_number_plan' => 1, 'noshow' => 0],
            ['id' => 2, 'plan' => 1, 'team' => 2, 'team_number_plan' => 5, 'noshow' => 0],
        ]);
        DB::table('activity_group')->insert([
            ['id' => 10, 'activity_type_detail' => 15, 'plan' => 1],
            ['id' => 11, 'activity_type_detail' => 16, 'plan' => 1],
        ]);
        DB::table('activity')->insert([
            $this->matchRow(20, 11, 16, '2026-03-15 09:00:00', table1: 1, team1: 1, table2: 2, team2: 2),
            $this->matchRow(21, 10, 15, '2026-03-15 09:05:00', table1: 1, team1: 1, table2: 2, team2: 2),
            $this->matchRow(22, 10, 15, '2026-03-15 09:45:00', table1: 2, team1: 3, table2: 1, team2: 5),
            $this->matchRow(23, 10, 15, '2026-03-15 10:00:00', table1: 1, team1: 1, table2: 2, team2: 4),
            $this->matchRow(24, 10, 15, '2026-03-15 10:30:00', table1: 1, team1: null, table2: 2, team2: 2),
            $this->matchRow(25, 10, 15, '2026-03-15 11:00:00', table1: 2, team1: 4, table2: 3, team2: 6),
            $this->matchRow(26, 10, 15, '2026-03-15 12:00:00', table1: 1, team1: 8, table2: 2, team2: 9),
        ]);

        $payload = app(PublicPlanService::class)->getTableMatches(1, 3, 1);

        $this->assertSame(1, $payload['plan_id']);
        $this->assertSame(3, $payload['program']);
        $this->assertSame(1, $payload['table']);
        $this->assertSame([
            [
                'start_time' => '2026-03-15 09:05:00',
                'team' => 1,
                'label' => 'Capricorns (12)',
                'volunteer' => false,
            ],
            [
                'start_time' => '2026-03-15 09:45:00',
                'team' => 5,
                'label' => 'SideTwo (7)',
                'volunteer' => false,
            ],
            [
                'start_time' => '2026-03-15 10:00:00',
                'team' => 1,
                'label' => 'Capricorns (12)',
                'volunteer' => false,
            ],
            [
                'start_time' => '2026-03-15 12:00:00',
                'team' => 8,
                'label' => 'T08 (Noch nicht angemeldet)',
                'volunteer' => false,
            ],
        ], $payload['matches']);
    }

    public function test_get_table_matches_names_the_empty_place_and_the_released_volunteer(): void
    {
        $this->seedTableMatchesWithEmptyPlace();
        $service = app(PublicPlanService::class);

        $matches = $service->getTableMatches(1, 3, 2)['matches'];
        $this->assertCount(2, $matches);
        $this->assertSame(
            ['team' => 2, 'label' => 'Side (7)', 'volunteer' => false],
            ['team' => $matches[0]['team'], 'label' => $matches[0]['label'], 'volunteer' => $matches[0]['volunteer']],
        );
        $this->assertSame(
            ['team' => 0, 'label' => 'Freiwilliges Team ohne Wertung', 'volunteer' => true],
            ['team' => $matches[1]['team'], 'label' => $matches[1]['label'], 'volunteer' => $matches[1]['volunteer']],
        );

        DB::table('publication')->where('event', 1)->update(['volunteer_public' => 1]);
        $matches = $service->getTableMatches(1, 3, 2)['matches'];
        $this->assertSame(
            ['team' => 2, 'label' => 'Side (7) (ohne Wertung)', 'volunteer' => true],
            ['team' => $matches[1]['team'], 'label' => $matches[1]['label'], 'volunteer' => $matches[1]['volunteer']],
        );
    }

    public function test_present_marks_the_empty_place_and_passes_the_volunteer_flag_on(): void
    {
        $row = static fn (array $over): object => (object) array_merge([
            'activity_group_id' => 1, 'activity_id' => 1, 'start_time' => '2026-03-15 09:00:00', 'end_time' => '2026-03-15 09:05:00',
            'activity_name' => 'M', 'program_name' => 'P', 'lane' => null, 'team' => null, 'activity_type_code' => 'r_match', 'table_1' => 1, 'table_1_team' => 4, 'table_2' => 2, 'table_2_team' => 0,
        ], $over);

        $groups = app(\App\Services\AudienceSchedule::class)->present(collect([
            $row(['activity_id' => 1]),
            $row(['activity_id' => 2, 'table_2_team' => 5, 'table_2_volunteer' => true]),
            $row(['activity_id' => 3, 'table_2_team' => null]),
            $row(['activity_id' => 4, 'activity_type_code' => 'r_round_1']),
        ]));
        $byId = collect(array_values($groups)[0]['activities'])->keyBy('activity_id');

        $this->assertTrue($byId[1]['table_2_empty']);
        $this->assertFalse($byId[1]['table_1_empty']);
        $this->assertFalse($byId[1]['table_2_volunteer']);
        $this->assertFalse($byId[2]['table_2_empty']);
        $this->assertTrue($byId[2]['table_2_volunteer']);
        $this->assertFalse($byId[3]['table_2_empty'], 'an absent team is not an empty place');
        $this->assertFalse($byId[4]['table_2_empty'], 'only matches, robot checks and alliance talks have an empty place');
    }

    private function seedTableMatchesWithEmptyPlace(): void
    {
        $this->seedTableMatchCatalog();
        DB::table('publication')->insert(['event' => 1, 'level' => 4, 'last_change' => '2026-03-15 00:00:00', 'volunteer_public' => 0]);
        DB::table('team')->insert(['id' => 2, 'event' => 1, 'first_program' => 3, 'name' => 'Side', 'location' => null, 'team_number_hot' => 7]);
        DB::table('team_plan')->insert(['id' => 2, 'plan' => 1, 'team' => 2, 'team_number_plan' => 2, 'noshow' => 0]);
        DB::table('activity_group')->insert(['id' => 10, 'activity_type_detail' => 15, 'plan' => 1]);
        DB::table('activity')->insert([
            $this->matchRow(20, 10, 15, '2026-03-15 09:00:00', table1: 1, team1: 1, table2: 2, team2: 2),
            $this->matchRow(21, 10, 15, '2026-03-15 09:30:00', table1: 1, team1: 1, table2: 2, team2: 0),
        ]);
        DB::table('activity')->where('id', 21)->update(['volunteer_team' => 2]);
    }

    /**
     * Team 1 schedule (08:00 opening, 09:00 match on 2026-03-15) with expired=no.
     *
     * @return list<int>
     */
    private function upcomingIds(array $query, bool $projectOntoEventDay): array
    {
        $fetcher = Mockery::mock(ActivityFetcherService::class);
        $fetcher->shouldReceive('fetchActivities')->andReturn(collect([
            $this->futureScheduleRow(
                activityId: 1,
                groupId: 10,
                code: 'f8_opening',
                atdId: 73,
                groupCode: 'f8_opening',
                start: '08:00:00',
                name: 'Eröffnung Future 8+',
            ),
            $this->futureScheduleRow(
                activityId: 2,
                groupId: 11,
                code: 'f8_r_match',
                atdId: 74,
                groupCode: 'f8_round_1',
                start: '09:00:00',
                name: 'Game Match',
                table1Team: 1,
                table2Team: 2,
            ),
        ]));
        $this->app->instance(ActivityFetcherService::class, $fetcher);

        $payload = app(PublicPlanService::class)->getSchedule(1, array_merge([
            'role' => 21,
            'team' => 1,
            'expired' => 'no',
        ], $query), $projectOntoEventDay);

        return collect($payload['groups'])->flatMap(
            fn (array $group) => collect($group['activities'])->pluck('activity_id')
        )->values()->all();
    }

    private function bindRoles(array $roles): void
    {
        $fetcher = Mockery::mock(RoleFetcherService::class);
        $fetcher->shouldReceive('fetchRoles')->andReturn(collect($roles));
        $this->app->instance(RoleFetcherService::class, $fetcher);
    }

    private function roleRow(
        int $id,
        int $publicPlan,
        string $name,
        ?string $groupLabel = null,
        ?string $differentiationParameter = 'lane',
        int $firstProgram = 3,
    ): object {
        $isF8 = $firstProgram === 8;

        return (object) [
            'id' => $id,
            'name' => $name,
            'name_short' => null,
            'first_program' => $firstProgram,
            'first_program_name' => $isF8 ? 'FUTURE_8' : 'Challenge',
            'first_program_sequence' => $isF8 ? 5 : 2,
            'first_program_display_name' => $isF8 ? 'Future 8+' : 'Challenge',
            'color_hex' => $isF8 ? '51bfb4' : 'ed1c24',
            'logo_stem' => $isF8 ? 'fll_future' : 'fll_challenge',
            'logo_white' => $isF8 ? 'future.png' : 'challenge.png',
            'differentiation_parameter' => $differentiationParameter,
            'public_plan' => $publicPlan,
            'group_label' => $groupLabel,
            'sequence' => $isF8 ? 2 : 4,
        ];
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->unsignedTinyInteger('level')->default(1);
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('days')->default(1);
            $table->string('slug')->nullable();
            $table->boolean('check_in_enabled')->default(false);
            $table->boolean('cockpit_enabled')->default(false);
            $table->text('qrcode')->nullable();
            $table->string('wifi_ssid')->nullable();
            $table->text('wifi_qrcode')->nullable();
            $table->text('wifi_password')->nullable();
            $table->text('wifi_instruction')->nullable();
            $table->string('link')->nullable();
        });

        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->string('color_hex')->nullable();
            $table->string('logo_stem')->nullable();
            $table->string('logo_white')->nullable();
        });

        Schema::create('plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->string('name')->nullable();
        });

        Schema::create('event_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
        });

        Schema::create('m_parameter', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('type')->default('integer');
            $table->string('value')->nullable();
            $table->unsignedInteger('first_program')->nullable();
            $table->string('min')->nullable();
            $table->string('max')->nullable();
            $table->string('step')->nullable();
        });

        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });

        Schema::create('team', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->string('name')->nullable();
            $table->string('location')->nullable();
            $table->string('organization')->nullable();
            $table->unsignedInteger('team_number_hot')->nullable();
        });

        Schema::create('room', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->string('navigation_instruction')->nullable();
            $table->boolean('is_accessible')->default(true);
        });

        Schema::create('team_plan', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('team');
            $table->unsignedInteger('team_number_plan');
            $table->unsignedInteger('room')->nullable();
            $table->boolean('noshow')->default(false);
        });

        Schema::create('m_role', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('name_short')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->unsignedInteger('first_program')->nullable();
            $table->string('differentiation_parameter')->nullable();
            $table->boolean('preview_matrix')->default(false);
            $table->boolean('pdf_export')->default(false);
            $table->boolean('public_plan')->default(false);
            $table->boolean('staffable')->default(false);
            $table->string('group_label')->nullable();
        });

        Schema::create('table_event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedTinyInteger('table_number');
            $table->string('table_name')->nullable();
        });

        Schema::create('publication', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedTinyInteger('level')->default(1);
            $table->timestamp('last_change')->nullable();
            $table->boolean('volunteer_public')->default(false);
        });

        Schema::create('m_activity_type_detail', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('code')->nullable();
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('activity_type')->default(0);
        });

        Schema::create('activity_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('plan');
        });

        Schema::create('activity', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('activity_group');
            $table->datetime('start');
            $table->datetime('end');
            $table->unsignedTinyInteger('jury_lane')->nullable();
            $table->unsignedInteger('jury_team')->nullable();
            $table->unsignedTinyInteger('table_1')->nullable();
            $table->unsignedInteger('table_1_team')->nullable();
            $table->unsignedTinyInteger('table_2')->nullable();
            $table->unsignedInteger('table_2_team')->nullable();
            $table->unsignedInteger('volunteer_team')->nullable();
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedTinyInteger('explore_group')->nullable();
        });
    }

    private function seedPlan(): void
    {
        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Test Event',
            'level' => 1,
            'date' => '2026-03-15',
            'days' => 1,
            'slug' => 'test',
            'check_in_enabled' => 0,
            'cockpit_enabled' => 0,
        ]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1, 'name' => 'Plan']);
        DB::table('m_first_program')->insert([
            [
                'id' => 3,
                'name' => 'CHALLENGE',
                'display_name' => 'Challenge',
                'sequence' => 2,
                'color_hex' => 'ed1c24',
                'logo_stem' => 'fll_challenge',
                'logo_white' => 'challenge.png',
            ],
        ]);
        DB::table('event_program')->insert(['id' => 1, 'event' => 1, 'first_program' => 3]);
        DB::table('m_parameter')->insert([
            'id' => 50,
            'name' => 'j_lanes',
            'type' => 'integer',
            'value' => '0',
            'first_program' => 3,
        ]);
        DB::table('plan_param_value')->insert([
            'id' => 1,
            'plan' => 1,
            'parameter' => 50,
            'set_value' => '3',
        ]);
    }

    private function attachFuture8(int $teams = 0, int $fields = 0): void
    {
        DB::table('m_first_program')->insert([
            [
                'id' => 8,
                'name' => 'FUTURE_8',
                'display_name' => 'Future 8+',
                'sequence' => 5,
                'color_hex' => '51bfb4',
                'logo_stem' => 'fll_future',
                'logo_white' => 'future.png',
            ],
        ]);
        DB::table('event_program')->insert(['id' => 2, 'event' => 1, 'first_program' => 8]);

        if ($teams > 0) {
            DB::table('m_parameter')->insert([
                'id' => 80,
                'name' => 'f8_teams',
                'type' => 'integer',
                'value' => '0',
                'first_program' => 8,
            ]);
            DB::table('plan_param_value')->insert([
                'id' => 80,
                'plan' => 1,
                'parameter' => 80,
                'set_value' => (string) $teams,
            ]);
        }

        if ($fields > 0) {
            DB::table('m_parameter')->insert([
                'id' => 81,
                'name' => 'f8_fields',
                'type' => 'integer',
                'value' => '0',
                'first_program' => 8,
            ]);
            DB::table('plan_param_value')->insert([
                'id' => 81,
                'plan' => 1,
                'parameter' => 81,
                'set_value' => (string) $fields,
            ]);
        }
    }

    private function seedLaneMeetingCatalog(): void
    {
        DB::table('m_activity_type_detail')->insert([
            [
                'id' => 17,
                'name' => 'Jurygespräch',
                'code' => 'j_with_team',
                'first_program' => 3,
                'activity_type' => 1,
            ],
            [
                'id' => 18,
                'name' => 'Juryberatung',
                'code' => 'j_scoring',
                'first_program' => 3,
                'activity_type' => 1,
            ],
            [
                'id' => 1,
                'name' => 'Explore judging',
                'code' => 'e_with_team',
                'first_program' => 1,
                'activity_type' => 1,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function activityRow(
        int $id,
        int $group,
        int $atd,
        string $start,
        int $lane,
        ?int $team,
    ): array {
        return [
            'id' => $id,
            'activity_group' => $group,
            'start' => $start,
            'end' => $start,
            'activity_type_detail' => $atd,
            'jury_lane' => $lane,
            'jury_team' => $team,
            'explore_group' => null,
        ];
    }

    private function futureScheduleRow(
        int $activityId,
        int $groupId,
        string $code,
        int $atdId,
        string $groupCode,
        string $start,
        string $name,
        ?int $table1Team = null,
        ?int $table2Team = null,
    ): object {
        return (object) [
            'activity_id' => $activityId,
            'activity_group_id' => $groupId,
            'start_time' => '2026-03-15 '.$start,
            'end_time' => '2026-03-15 '.$start,
            'activity_name' => $name,
            'activity_atd_name' => $name,
            'activity_type_detail_id' => $atdId,
            'activity_type_code' => $code,
            'activity_presence' => 'punctual',
            'activity_first_program_id' => 8,
            'activity_first_program_name' => 'Future 8+',
            'activity_description' => null,
            'group_atd_name' => $groupCode,
            'group_first_program_id' => 8,
            'group_first_program_name' => 'Future 8+',
            'group_description' => null,
            'group_activity_type_code' => $groupCode,
            'group_presence' => 'punctual',
            'lane' => null,
            'team' => null,
            'table_1' => $table1Team !== null ? 1 : null,
            'table_1_name' => null,
            'table_1_team' => $table1Team,
            'table_2' => $table2Team !== null ? 2 : null,
            'table_2_name' => null,
            'table_2_team' => $table2Team,
            'program_name' => 'Future 8+',
            'jury_team_name' => null,
            'table_1_team_name' => null,
            'table_2_team_name' => null,
            'room_type_id' => null,
            'room_type_name' => null,
            'room_id' => null,
            'room_name' => 'Halle',
            'room_navigation' => null,
            'room_is_accessible' => 1,
            'extra_block_id' => null,
            'extra_block_type' => null,
        ];
    }

    private function seedTableMatchCatalog(): void
    {
        DB::table('m_activity_type_detail')->insert([
            [
                'id' => 15,
                'name' => 'Match',
                'code' => 'r_match',
                'first_program' => 3,
                'activity_type' => 1,
            ],
            [
                'id' => 16,
                'name' => 'Robot-Check',
                'code' => 'r_check',
                'first_program' => 3,
                'activity_type' => 1,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function matchRow(
        int $id,
        int $group,
        int $atd,
        string $start,
        int $table1,
        ?int $team1,
        int $table2,
        ?int $team2,
    ): array {
        return [
            'id' => $id,
            'activity_group' => $group,
            'start' => $start,
            'end' => $start,
            'activity_type_detail' => $atd,
            'jury_lane' => null,
            'jury_team' => null,
            'table_1' => $table1,
            'table_1_team' => $team1,
            'table_2' => $table2,
            'table_2_team' => $team2,
            'explore_group' => null,
        ];
    }
}
