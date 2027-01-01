<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\User;
use App\Services\CockpitRoomSearchService;
use App\Services\CockpitService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Cockpit: who is in room A.13? */
class CockpitRoomSearchTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    /** Rooms */
    private const JURY = 1;

    private const HALL = 2;

    /** Activity types, also used as room types */
    private const TALK = 1;

    private const BRIEFING = 2;

    private const MATCH = 3;

    private const LUNCH = 4;

    private const ALLIANCE = 5;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Carbon::setTestNow('2026-11-14 09:15:00'); // 10:15 in Berlin
        $this->createSchema();
        $this->seedPlan();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_spelling_of_the_room_does_not_matter(): void
    {
        foreach (['A.13', 'a13', 'A 13', ' a-13 '] as $query) {
            $this->assertSame(['A.13'], array_column($this->search($query), 'name'), $query);
        }
        $this->assertSame([], $this->search('a'));
        $this->assertSame([], $this->search('.a.'));
        $this->assertSame([], $this->search('Geheim'), 'Room of another event');

        DB::table('room')->insert(['id' => 5, 'event' => 1, 'name' => 'A.1', 'sequence' => 9]);
        $this->assertSame(['A.13'], array_column($this->search('A13'), 'name'));
        DB::table('room')->insert(['id' => 6, 'event' => 1, 'name' => 'XA13', 'sequence' => 0]);
        $this->assertSame(['A.13', 'XA13'], array_column($this->search('A13'), 'name'), 'Exact name first');
    }

    public function test_jury_room_finds_its_group_and_the_team(): void
    {
        $this->activity(self::TALK, '10:00', '10:35', ['jury_lane' => 1, 'jury_team' => 1]);
        $this->activity(self::BRIEFING, '14:00', '14:30');

        $sections = $this->sections('A13');

        $this->assertSame(['now', 'later'], array_keys($sections));
        $this->assertSame(['Ada Eins', 'Alpha'], array_column($sections['now'], 'name'));
        $this->assertSame('Juror:in (Jury-Gruppe 1)', $sections['now'][0]['role']);
        $this->assertSame(['Jurygespräch', '10:00', '10:35'], [
            $sections['now'][0]['activity'], $sections['now'][0]['start'], $sections['now'][0]['end'],
        ]);
        // Internal meeting: all groups, but nobody twice. Group 3 has nobody, group 4 is not needed.
        $this->assertSame(['Ben Zwei', null], array_column($sections['later'], 'name'));
        $this->assertSame('Juror:in (Jury-Gruppe 3)', $sections['later'][1]['role']);
        $this->assertNull($sections['later'][1]['subject_id']);
    }

    public function test_tables_and_table_pairs_are_told_apart(): void
    {
        $this->activity(self::MATCH, '10:00', '10:30', ['table_1' => 1, 'table_1_team' => 1, 'table_2' => 2, 'table_2_team' => 0]);
        $this->activity(self::ALLIANCE, '10:00', '10:30', ['table_1' => 3, 'table_1_team' => 1, 'table_2' => 4]);

        $sections = $this->sections('Aula');

        $names = array_column($sections['now'], 'name');
        sort($names);
        // Team number 1 exists in both programs; each match brings its own. Referee of table 3 is not here.
        $this->assertSame(['Alpha', 'Future', 'Pia Paar', 'Tom Tisch'], $names);
    }

    public function test_lunch_does_not_list_every_juror(): void
    {
        $this->activity(self::LUNCH, '12:00', '13:00');

        $this->assertSame(['Mona Moderation'], array_column($this->sections('Aula')['later'], 'name'));
    }

    public function test_now_later_and_earlier_follow_the_clock_and_the_day(): void
    {
        $this->activity(self::TALK, '09:00', '09:35', ['jury_lane' => 2, 'jury_team' => 2]);
        $this->activity(self::TALK, '10:00', '10:35', ['jury_lane' => 1, 'jury_team' => 1]);
        $this->activity(self::TALK, '11:00', '11:35', ['jury_lane' => 1, 'jury_team' => 2]);
        $this->activity(self::TALK, '08:00', '08:35', ['jury_lane' => 1], '2026-11-15');

        $sections = $this->sections('A13');
        $this->assertSame(['Ada Eins', 'Alpha'], array_column($sections['now'], 'name'));
        $this->assertSame(['Beta'], array_column($sections['later'], 'name'));
        $this->assertSame(['Ben Zwei'], array_column($sections['earlier'], 'name'));

        $sections = $this->sections('A13', Carbon::parse('2026-11-14 10:50', 'Europe/Berlin'));
        $this->assertSame(['later', 'earlier'], array_keys($sections));
        $this->assertSame(['Ada Eins', 'Beta'], array_column($sections['later'], 'name'));

        $sections = $this->sections('A13', Carbon::parse('2026-11-15 08:10', 'Europe/Berlin'));
        $this->assertSame(['now'], array_keys($sections));
    }

    public function test_team_area_and_status(): void
    {
        DB::table('team_plan')->where('team', 1)->update(['room' => self::JURY]);
        DB::table('check_in')->insert([
            ['event' => 1, 'subject_type' => CheckIn::SUBJECT_VOLUNTEER, 'subject_id' => 2, 'status' => CheckIn::STATUS_CHECKED_IN],
        ]);
        DB::table('team_plan')->where('team', 1)->update(['noshow' => true]);
        $this->activity(self::TALK, '10:00', '10:35', ['jury_lane' => 1]);

        $sections = $this->sections('A13');
        $this->assertSame('checked_in', $sections['now'][0]['status']);
        $this->assertSame(['Alpha'], array_column($sections['area'], 'name'));
        $this->assertSame('no_show', $sections['area'][0]['status']);

        DB::table('check_in')->update(['status' => CheckIn::STATUS_NO_SHOW, 'no_show_reason' => 'Krank', 'no_show_source' => 'Kim']);
        $entry = $this->sections('A13')['now'][0];
        $this->assertSame(['no_show', 'Krank', 'Kim'], [$entry['status'], $entry['no_show_reason'], $entry['no_show_source']]);
    }

    public function test_room_without_plan_or_activities_is_still_found(): void
    {
        $this->assertSame([['id' => self::HALL, 'name' => 'Aula', 'sections' => []]], $this->search('aula'));
        DB::table('plan')->delete();
        $this->assertSame([['id' => self::HALL, 'name' => 'Aula', 'sections' => []]], $this->search('aula'));
    }

    public function test_app_and_flow_deliver_rooms_and_guard_the_test_clock(): void
    {
        $this->activity(self::TALK, '10:00', '10:35', ['jury_lane' => 1]);
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $flow = '/api/events/1/cockpit/phonebook?q=a13';
        $app = '/api/cockpit/day-event/phonebook?q=a13';

        $this->getJson($app)->assertUnauthorized();
        $this->actingAsUser(admin: false);
        $this->getJson($flow.'&test_time=09:00&test_day=1')->assertOk()->assertJsonPath('rooms.0.sections.0.key', 'now');
        Carbon::setTestNow('2026-11-13 12:00:00'); // the day before
        $this->getJson($flow.'&test_time=09:00&test_day=1')->assertOk()->assertJsonPath('rooms.0.sections.0.key', 'later');

        Carbon::setTestNow('2026-11-13 09:15:00');
        $token = (string) $this->postJson('/api/cockpit/day-event/session', ['pin' => '654321'])->assertOk()->json('token');
        $this->withHeader('X-Cockpit-Token', $token);
        $this->getJson($app)->assertOk()->assertJsonPath('rooms.0.sections.0.entries.0.name', 'Ada Eins');
        $clock = (string) app(CockpitService::class)->makeTestClockToken(Event::query()->findOrFail(1), '12:00', 1);
        $this->getJson($app.'&test_clock='.urlencode($clock))->assertOk()->assertJsonPath('rooms.0.sections.0.key', 'earlier');
        $this->getJson($app.'&test_clock=erfunden')->assertStatus(422);
    }

    /** @return list<array<string, mixed>> */
    public function test_two_explore_groups_are_told_apart(): void
    {
        $explore = FirstProgram::EXPLORE->value;
        DB::table('m_first_program')->insert(['id' => $explore, 'name' => 'EXPLORE', 'logo_stem' => 'fll_explore']);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => $explore]);
        foreach (['e_mode' => 5, 'e1_teams' => 1, 'e2_teams' => 1, 'e1_lanes' => 1] as $name => $value) {
            $parameter = DB::table('m_parameter')->insertGetId(['name' => $name, 'first_program' => $explore]);
            DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => $parameter, 'set_value' => $value]);
        }
        DB::table('m_activity_type_detail')->insert(['id' => 21, 'name' => 'Begutachtung', 'code' => 'code_21', 'first_program' => $explore]);
        DB::table('room_type_room')->insert(['room_type' => 21, 'room' => self::JURY, 'event' => 1]);
        foreach ([9, 32] as $role) {
            DB::table('m_visibility')->insert(['activity_type_detail' => 21, 'role' => $role]);
        }
        foreach ([1 => 'Frueh', 2 => 'Spaet'] as $number => $name) {
            DB::table('team')->insert(['id' => 20 + $number, 'name' => $name, 'event' => 1, 'first_program' => $explore]);
            DB::table('team_plan')->insert(['team' => 20 + $number, 'plan' => 1, 'team_number_plan' => $number]);
            $this->activity(21, $number === 1 ? '10:00' : '15:00', $number === 1 ? '10:30' : '15:30', [
                'jury_lane' => $number, 'jury_team' => $number, 'explore_group' => $number,
            ]);
        }
        $this->role(9, 'Gutachter:in', 'lane', 'Gruppe', [[1, false, 'Gerda Eins'], [2, false, 'Gero Zwei']], $explore);
        $this->role(32, 'Leitung', null, null, [[null, false, 'Lea Leitung']], $explore);

        $sections = $this->sections('A13');

        $this->assertSame([
            ['Gero Zwei', 'Gutachter:in (Gruppe 2, Nachmittag)', null], ['Spaet', null, 2],
        ], array_map(fn (array $entry) => [$entry['name'], $entry['role'], $entry['explore_group'] ?? null], $sections['later']));
        $this->assertEqualsCanonicalizing([
            ['Gerda Eins', 'Gutachter:in (Gruppe 1, Vormittag)', null], ['Lea Leitung', 'Leitung (Vormittag)', null], ['Frueh', null, 1],
        ], array_map(fn (array $entry) => [$entry['name'], $entry['role'], $entry['explore_group'] ?? null], $sections['now']));

        // In the afternoon the morning lead is not in the room any more.
        $afternoon = $this->sections('A13', Carbon::parse('2026-11-14 15:05', 'Europe/Berlin'));
        $this->assertNotContains('Lea Leitung', array_column($afternoon['now'], 'name'));
    }

    private function search(string $query, ?Carbon $pivot = null): array
    {
        return app(CockpitRoomSearchService::class)->search(Event::query()->findOrFail(1), $query, $pivot);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function sections(string $query, ?Carbon $pivot = null): array
    {
        return array_column($this->search($query, $pivot)[0]['sections'], 'entries', 'key');
    }

    private function actingAsUser(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturn(true);
        $this->actingAs($user);
    }

    private function activity(int $type, string $start, string $end, array $values = [], string $day = '2026-11-14'): void
    {
        $group = DB::table('activity_group')->insertGetId(['plan' => 1, 'activity_type_detail' => $type]);
        DB::table('activity')->insert($values + [
            'activity_group' => $group,
            'activity_type_detail' => $type,
            'room_type' => $type,
            'start' => "$day $start:00",
            'end' => "$day $end:00",
        ]);
    }

    private function seedPlan(): void
    {
        DB::table('m_season')->insert(['id' => 1, 'year' => 2026]);
        DB::table('event')->insert([
            'id' => 1, 'name' => 'Day Event', 'slug' => 'day-event', 'season' => 1, 'date' => '2026-11-14', 'days' => 2,
            'cockpit_enabled' => true, 'cockpit_pin' => app(CockpitService::class)->encryptPin('654321'),
        ]);
        DB::table('m_first_program')->insert([
            ['id' => self::C, 'name' => 'CHALLENGE', 'logo_stem' => 'fll_challenge'],
            ['id' => self::F8, 'name' => 'FUTURE_8', 'logo_stem' => 'fll_future8'],
        ]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('room')->insert([
            ['id' => self::JURY, 'event' => 1, 'name' => 'A.13', 'sequence' => 1],
            ['id' => self::HALL, 'event' => 1, 'name' => 'Aula', 'sequence' => 2],
            ['id' => 3, 'event' => 2, 'name' => 'Geheim', 'sequence' => 1],
        ]);
        foreach ([
            [self::TALK, 'Jurygespräch', self::C, self::JURY, [4]],
            [self::BRIEFING, 'Juryberatung', self::C, self::JURY, [4]],
            [self::MATCH, 'Robot-Game', self::C, self::HALL, [5, 6]],
            [self::LUNCH, 'Mittagessen', null, self::HALL, [2, 4, 5, 6]],
            [self::ALLIANCE, 'Allianz', self::F8, self::HALL, [35]],
        ] as [$id, $name, $program, $room, $roles]) {
            DB::table('m_activity_type_detail')->insert(['id' => $id, 'name' => $name, 'code' => "code_$id", 'first_program' => $program]);
            DB::table('room_type_room')->insert(['room_type' => $id, 'room' => $room, 'event' => 1]);
            foreach ($roles as $role) {
                DB::table('m_visibility')->insert(['activity_type_detail' => $id, 'role' => $role]);
            }
        }
        foreach ([[1, 'Alpha', self::C, 1], [2, 'Beta', self::C, 2], [3, 'Future', self::F8, 1]] as [$id, $name, $program, $number]) {
            DB::table('team')->insert(['id' => $id, 'name' => $name, 'event' => 1, 'first_program' => $program]);
            DB::table('team_plan')->insert(['team' => $id, 'plan' => 1, 'team_number_plan' => $number]);
        }

        $this->role(2, 'Moderator:in', null, null, [[null, false, 'Mona Moderation']]);
        $this->role(4, 'Juror:in', 'lane', 'Jury-Gruppe', [
            [1, false, 'Ada Eins'], [2, false, 'Ben Zwei'], [3, false, null], [4, true, null],
        ]);
        $this->role(5, 'Schiedsrichter:in', 'table', 'Gruppe', [[1, false, 'Tom Tisch'], [3, false, 'Uwe Unbeteiligt']]);
        $this->role(35, 'Betreuer:in', 'table_pair', 'Paar', [[1, false, 'Otto Ohne'], [2, false, 'Pia Paar']], self::F8);
        // Local role without activities.
        DB::table('event_staffing_role')->insert(['event' => 1, 'm_role' => null, 'label' => 'Kuchen', 'min' => 1]);
    }

    /** @param  list<array{0: ?int, 1: bool, 2: ?string}>  $groups */
    private function role(int $id, string $name, ?string $differentiation, ?string $groupLabel, array $groups, int $program = self::C): void
    {
        DB::table('m_role')->insert([
            'id' => $id, 'name' => $name, 'first_program' => $program, 'differentiation_parameter' => $differentiation,
        ]);
        $role = DB::table('event_staffing_role')->insertGetId([
            'event' => 1, 'm_role' => $id, 'label' => $name, 'group_label' => $groupLabel, 'min' => 1,
        ]);
        foreach ($groups as [$index, $surplus, $person]) {
            $group = $index === null ? null : DB::table('event_staffing_group')->insertGetId([
                'event_staffing_role' => $role, 'group_index' => $index, 'surplus' => $surplus,
            ]);
            if ($person !== null) {
                [$first, $last] = explode(' ', $person);
                DB::table('event_staffing_assignment')->insert([
                    'event_staffing_role' => $role,
                    'event_staffing_group' => $group,
                    'volunteer_person' => DB::table('volunteer_person')->insertGetId(['first_name' => $first, 'last_name' => $last]),
                ]);
            }
        }
    }

    private function createSchema(): void
    {
        $columns = [
            'm_season' => ['year'],
            'event' => ['name', 'slug', 'season', 'date', 'days', 'level', 'regional_partner', 'link', 'cockpit_enabled', 'cockpit_pin'],
            'm_first_program' => ['name', 'display_name', 'official_name', 'letter', 'sequence', 'logo_stem', 'color_hex'],
            'event_program' => ['event', 'first_program', 'draht_id'],
            'plan' => ['event'],
            'publication' => ['event', 'level', 'last_change', 'volunteer_public'],
            'team' => ['name', 'event', 'first_program', 'organization', 'location', 'team_number_hot'],
            'team_plan' => ['team', 'plan', 'team_number_plan', 'room', 'noshow'],
            'activity_group' => ['plan', 'activity_type_detail', 'explore_group'],
            'activity' => [
                'activity_group', 'activity_type_detail', 'explore_group', 'start', 'end', 'room_type', 'jury_lane', 'jury_team',
                'table_1', 'table_1_team', 'table_2', 'table_2_team', 'extra_block', 'slot_team', 'volunteer_team',
            ],
            'm_activity_type' => ['name', 'overview_plan_column'],
            'm_activity_type_detail' => [
                'name', 'name_preview', 'code', 'first_program', 'activity_type', 'presence', 'description', 'link',
            ],
            'extra_block' => ['name', 'type', 'room', 'first_program', 'description', 'link'],
            'm_room_type' => ['name', 'sequence'],
            'room' => ['event', 'name', 'navigation_instruction', 'sequence', 'is_accessible'],
            'room_type_room' => ['room_type', 'room', 'event'],
            'table_event' => ['event', 'first_program', 'table_number', 'table_name'],
            'm_parameter' => ['name', 'value', 'first_program'],
            'plan_param_value' => ['plan', 'parameter', 'set_value'],
            'm_visibility' => ['activity_type_detail', 'role'],
            'm_role' => ['name', 'first_program', 'sequence', 'differentiation_parameter'],
            'event_staffing_role' => ['event', 'm_role', 'label', 'group_label', 'min', 'sequence', 'surplus'],
            'event_staffing_group' => ['event_staffing_role', 'group_index', 'surplus'],
            'event_staffing_assignment' => ['event_staffing_role', 'event_staffing_group', 'volunteer_person'],
            'volunteer_person' => ['first_name', 'last_name', 'email', 'mobile', 'organization', 'regional_partner'],
            'check_in' => [
                'event', 'subject_type', 'subject_id', 'status', 'checked_in_at', 'reception_note', 'no_show_reason', 'no_show_source',
                'created_at', 'updated_at',
            ],
        ];
        Schema::disableForeignKeyConstraints();
        foreach ($columns as $table => $names) {
            Schema::dropIfExists($table);
            Schema::create($table, function (Blueprint $blueprint) use ($names) {
                $blueprint->increments('id');
                foreach ($names as $name) {
                    // Numbers stay numbers: sqlite keeps the type of the value.
                    $blueprint->addColumn('integer', $name)->nullable();
                }
            });
        }
        Schema::enableForeignKeyConstraints();
    }
}
