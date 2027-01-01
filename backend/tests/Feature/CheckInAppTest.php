<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Models\CheckIn;
use App\Models\Event;
use App\Services\CheckInService;
use App\Services\CockpitScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Check-In app at the reception, with a PIN session. */
class CheckInAppTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const E = FirstProgram::EXPLORE->value;

    private const BASE = '/api/check-in/day-event';

    /** Activity types, also used as room types */
    private const TALK = 1;

    private const MATCH = 2;

    private const LUNCH = 3;

    private const ALLIANCE = 4;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Carbon::setTestNow('2026-11-14 08:00:00'); // 09:00 in Berlin
        $this->createSchema();
        $this->seedPlan();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_next_activities_follow_the_own_group(): void
    {
        $talk = $this->group(self::TALK);
        $this->activity($talk, self::TALK, '10:00', ['jury_lane' => 1, 'room_type' => 11]);
        $this->activity($talk, self::TALK, '10:00', ['jury_lane' => 2, 'room_type' => 12]);
        $match = $this->group(self::MATCH);
        $this->activity($match, self::MATCH, '10:30', ['table_1' => 1, 'table_2' => 2]);
        $this->activity($match, self::MATCH, '10:40', ['table_1' => 3, 'table_2' => 4]);
        $alliance = $this->group(self::ALLIANCE);
        $this->activity($alliance, self::ALLIANCE, '10:20', ['table_1' => 1, 'table_2' => 2]);
        $this->activity($alliance, self::ALLIANCE, '10:25', ['table_1' => 3, 'table_2' => 4]);
        $this->activity($this->group(self::LUNCH), self::LUNCH, '12:00');

        $lunch = ['start' => '12:00', 'room' => 'Aula', 'title' => 'Mittagessen'];
        $second = $this->assign(4, 'lane', 2);
        $this->assertSame([['start' => '10:00', 'room' => 'A2', 'title' => 'Jurygespräch'], $lunch], $this->next($second));
        $this->assertSame('A1', $this->next($this->assign(4, 'lane', 1))[0]['room']);
        $this->assertSame([$lunch], $this->next($this->assign(4, 'lane', 3)), 'No jury talk for group 3');
        $this->assertSame([$lunch], $this->next($this->assign(4, 'lane', null)), 'Group unknown: no room of another group');
        $this->assertSame(['10:40', '12:00'], array_column($this->next($this->assign(5, 'table', 3)), 'start'));
        $this->assertSame(['10:25', '12:00'], array_column($this->next($this->assign(35, 'table_pair', 2)), 'start'));

        // Two assignments: the next two of both, the shared lunch only once.
        $this->assign(5, 'table', 1, $second);
        $this->assertSame(['10:00', '10:30'], array_column($this->next($second), 'start'));

        // Local role without a schedule.
        $role = DB::table('event_staffing_role')->insertGetId(['event' => 1, 'label' => 'Kuchen']);
        $person = $this->person();
        DB::table('event_staffing_assignment')->insert(['event_staffing_role' => $role, 'volunteer_person' => $person]);
        $this->assertSame([], $this->next($person));
    }

    public function test_the_note_is_kept_without_a_check_in_and_through_every_change(): void
    {
        $this->patchJson(self::BASE.'/team/1/note', ['reception_note' => 'x'])->assertUnauthorized();
        $this->unlock();

        $note = fn (?string $text) => $this->patchJson(self::BASE.'/team/1/note', ['reception_note' => $text])->assertOk();
        $note('')->assertJsonPath('reception_note', null);
        $this->assertSame(0, CheckIn::query()->count());

        $note('kommt später')->assertJsonPath('reception_note', 'kommt später')->assertJsonPath('status', null);
        $this->getJson(self::BASE.'/overview')->assertOk()->assertJsonPath('totals.teams_checked_in', 0);
        $this->getJson(self::BASE.'/roster?scope=teams')->assertOk()
            ->assertJsonPath('sections.0.groups.0.items.0.status', null);

        foreach (['checked_in', 'no_show', 'open', 'checked_in', 'open'] as $status) {
            $this->setStatus($status)->assertOk()
                ->assertJsonPath('status', $status === 'open' ? null : $status)
                ->assertJsonPath('checked_in_at', $status === 'checked_in' ? '2026-11-14 09:00' : null)
                ->assertJsonPath('reception_note', 'kommt später');
        }
        app(CheckInService::class)->setStatus($this->event(), CheckIn::SUBJECT_TEAM, 1, ['status' => 'no_show'], 'Cockpit');
        $this->getJson(self::BASE.'/team/1')->assertOk()->assertJsonPath('reception_note', 'kommt später');
        $this->setStatus('open')->assertOk();

        $note('');
        $this->assertSame(0, CheckIn::query()->count());
    }

    public function test_a_note_for_a_no_show_from_the_team_list_changes_nothing_else(): void
    {
        DB::table('team_plan')->where('team', 1)->update(['noshow' => true]);
        $this->unlock();

        $this->patchJson(self::BASE.'/team/1/note', ['reception_note' => 'abgesagt'])->assertOk()
            ->assertJsonPath('status', 'no_show')->assertJsonPath('reception_note', 'abgesagt');
        $this->assertTrue((bool) DB::table('team_plan')->where('team', 1)->value('noshow'));
    }

    public function test_the_reception_sets_and_takes_back_a_no_show(): void
    {
        $this->setStatus('no_show')->assertUnauthorized();
        $this->unlock();

        $this->setStatus('no_show', 'Bus defekt')->assertOk()
            ->assertJsonPath('no_show_reason', 'Bus defekt')->assertJsonPath('no_show_source', 'Check-In');
        $this->assertTrue($this->flag());
        $this->setStatus('checked_in')->assertOk()->assertJsonPath('no_show_reason', null);
        $this->assertFalse($this->flag());

        // The first check-in time counts.
        Carbon::setTestNow('2026-11-14 08:30:00');
        $this->setStatus('checked_in')->assertOk()->assertJsonPath('checked_in_at', '2026-11-14 09:00');

        $this->putJson(self::BASE.'/team/1/status', ['status' => 'no_show', 'reported_by' => 'Coach Alex'])->assertOk()
            ->assertJsonPath('no_show_reason', null)->assertJsonPath('no_show_source', 'Coach Alex');
        $this->setStatus('open')->assertOk()->assertJsonPath('no_show_source', null);

        // Without a reason, and one from the team list, which has no source.
        $this->setStatus('no_show')->assertOk()->assertJsonPath('no_show_reason', null);
        $this->setStatus('open')->assertOk();
        DB::table('team_plan')->where('team', 1)->update(['noshow' => true]);
        $this->getJson(self::BASE.'/team/1/status')->assertOk()
            ->assertJsonPath('status', 'no_show')->assertJsonPath('no_show_source', null);
        $this->setStatus('checked_in')->assertOk();
        $this->assertFalse($this->flag());

        $this->setStatus('quatsch')->assertUnprocessable();
        $this->putJson(self::BASE.'/team/2/status', ['status' => 'no_show'])->assertNotFound();
    }

    public function test_the_list_has_everybody_by_status(): void
    {
        DB::table('team')->insert(['id' => 3, 'name' => 'Beta', 'event' => 1, 'first_program' => self::C]);
        $this->unlock();
        $this->setStatus('checked_in')->assertOk();

        $sections = $this->getJson(self::BASE.'/roster?scope=teams')->assertOk()->json('sections');
        $this->assertSame(['open', 'no_show', 'checked_in'], array_column($sections, 'key'));
        $this->assertSame(['Beta'], array_column($sections[0]['groups'][0]['items'], 'label'));
        $this->assertSame([], $sections[1]['groups']);
        $this->assertSame(['Alpha'], array_column($sections[2]['groups'][0]['items'], 'label'));
    }

    public function test_sharing_the_status_is_gone(): void
    {
        $this->unlock();
        $this->getJson(self::BASE.'/share')->assertNotFound();
    }

    public function test_a_reset_keeps_no_shows_of_the_team_list(): void
    {
        $this->unlock();
        $this->setStatus('no_show')->assertOk();
        app(CheckInService::class)->resetRecords($this->event());
        $this->assertFalse($this->flag());

        DB::table('team_plan')->where('team', 1)->update(['noshow' => true]);
        app(CheckInService::class)->resetRecords($this->event());
        $this->assertTrue($this->flag());
    }

    public function test_closed_expired_and_foreign(): void
    {
        $this->unlock();
        $this->getJson(self::BASE.'/team/2')->assertNotFound();
        $this->patchJson(self::BASE.'/team/2/note', ['reception_note' => 'x'])->assertNotFound();

        DB::table('event')->where('id', 1)->update(['check_in_enabled' => false]);
        $this->getJson(self::BASE.'/overview')->assertStatus(423);
        DB::table('event')->where('id', 1)->update(['check_in_enabled' => true]);

        Carbon::setTestNow('2026-11-15 08:01:00');
        $this->getJson(self::BASE.'/overview')->assertUnauthorized();
    }

    public function test_two_explore_groups_split_teams_into_morning_and_afternoon(): void
    {
        $this->explore(2, 2);
        DB::table('check_in')->insert(['event' => 1, 'subject_type' => 'team', 'subject_id' => 11, 'status' => 'checked_in']);
        $service = app(CheckInService::class);

        $lines = collect($service->overview($this->event())['teams']);
        $this->assertSame(5, $lines->firstWhere('kind', 'global')['total']);
        $this->assertSame(
            [[1, 1, 2], [2, 0, 1], [0, 0, 1]],
            $lines->where('program_id', self::E)->map(fn (array $line) => [$line['explore_group'], $line['checked_in'], $line['total']])->values()->all(),
        );
        $this->assertNull($lines->firstWhere('program_id', self::C)['explore_group']);

        // By name the afternoon team would come first.
        $open = collect($service->roster($this->event(), 'teams')['sections'])->firstWhere('key', 'open')['groups'];
        $this->assertSame(
            [[1, ['Mitte']], [2, ['Abend']], [0, ['Neu']]],
            collect($open)->where('program_id', self::E)->map(fn (array $group) => [$group['explore_group'], array_column($group['items'], 'label')])->values()->all(),
        );

        $teams = collect($service->overviewAttendance($this->event())['scopes'])->firstWhere('program_id', self::E)['teams'];
        $this->assertEquals(['Abend' => 2, 'Frueh' => 1, 'Mitte' => 1, 'Neu' => 0], array_column($teams, 'explore_group', 'label'));
        $this->assertSame([2], array_column($service->search($this->event(), 'abend'), 'explore_group'));
        $this->assertSame([null], array_column($service->search($this->event(), 'alpha'), 'explore_group'));
    }

    /** @return array<string, array{int, int}> */
    public static function oneExploreGroup(): array
    {
        return ['morning only' => [4, 0], 'afternoon only' => [0, 4]];
    }

    #[DataProvider('oneExploreGroup')]
    public function test_one_explore_group_is_not_split(int $morning, int $afternoon): void
    {
        $this->explore($morning, $afternoon);
        $this->exploreActivities();
        $service = app(CheckInService::class);

        $lines = collect($service->overview($this->event())['teams'])->where('program_id', self::E);
        $this->assertSame([[null, 4]], $lines->map(fn (array $line) => [$line['explore_group'], $line['total']])->values()->all());
        $groups = collect($service->roster($this->event(), 'teams')['sections'])->firstWhere('key', 'open')['groups'];
        $this->assertCount(1, collect($groups)->where('program_id', self::E));
        $this->assertSame([null], array_column($service->search($this->event(), 'abend'), 'explore_group'));

        $lead = $this->exploreHelper(32, 'Leitung', null);
        $this->assertSame(['10:00', '15:00'], array_column($this->next($lead), 'start'));
        $helpers = collect($service->roster($this->event(), 'helpers')['sections'])->firstWhere('key', 'open')['groups'];
        $this->assertSame('Leitung', $helpers[0]['items'][0]['subtitle']);
        $state = app(CockpitScheduleService::class)->state($this->event(), Carbon::parse('2026-11-14 15:05', 'Europe/Berlin'));
        $this->assertSame([['Begutachtung', null]], array_map(fn (array $item) => [$item['name'], $item['explore_group']], $state['now']));
    }

    public function test_two_explore_groups_label_helpers_and_the_morning_lead_has_no_afternoon(): void
    {
        $this->explore(2, 2);
        $this->exploreActivities();
        $lead = $this->exploreHelper(32, 'Leitung', null);
        $this->exploreHelper(9, 'Gutachter:in', 1);
        $this->exploreHelper(9, 'Gutachter:in', 2);

        $this->assertSame(['10:00'], array_column($this->next($lead), 'start'));

        $groups = collect(app(CheckInService::class)->roster($this->event(), 'helpers')['sections'])->firstWhere('key', 'open')['groups'];
        $this->assertCount(1, $groups);
        $this->assertEqualsCanonicalizing([
            'Leitung (Vormittag)', 'Gutachter:in (Gruppe 1, Vormittag)', 'Gutachter:in (Gruppe 2, Nachmittag)',
        ], array_column($groups[0]['items'], 'subtitle'));
    }

    public function test_cockpit_schedule_names_the_explore_group(): void
    {
        $this->explore(2, 2);
        $this->exploreActivities();
        $at = fn (string $time) => array_map(
            fn (array $item) => [$item['name'], $item['explore_group']],
            app(CockpitScheduleService::class)->state($this->event(), Carbon::parse("2026-11-14 $time", 'Europe/Berlin'))['now'],
        );

        $this->assertSame([['Begutachtung (Vormittag)', 1]], $at('10:05'));
        $this->assertSame([['Begutachtung (Nachmittag)', 2]], $at('15:05'));
        $this->assertSame([['Eröffnung (Nachmittag)', 2]], $at('14:05'), 'Not twice');
    }

    /** Four Explore teams: two with the first numbers, one with number 3, one without a place in the plan. */
    private function explore(int $morning, int $afternoon): void
    {
        DB::table('m_first_program')->insert(['id' => self::E, 'name' => 'EXPLORE', 'logo_stem' => 'fll_explore', 'sequence' => 1]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => self::E]);
        foreach (['e_mode' => 5, 'e1_teams' => $morning, 'e2_teams' => $afternoon, 'e1_lanes' => 1, 'e2_lanes' => 1] as $name => $value) {
            $parameter = DB::table('m_parameter')->insertGetId(['name' => $name, 'value' => 0, 'first_program' => self::E]);
            DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => $parameter, 'set_value' => $value]);
        }
        foreach ([11 => ['Frueh', 1], 12 => ['Mitte', 2], 13 => ['Abend', 3], 14 => ['Neu', null]] as $id => [$name, $number]) {
            DB::table('team')->insert(['id' => $id, 'name' => $name, 'event' => 1, 'first_program' => self::E]);
            if ($number !== null) {
                DB::table('team_plan')->insert(['team' => $id, 'plan' => 1, 'team_number_plan' => $number]);
            }
        }
    }

    private function exploreActivities(): void
    {
        foreach ([[21, 'Begutachtung'], [22, 'Eröffnung (Nachmittag)']] as [$type, $name]) {
            DB::table('m_activity_type_detail')->insert(['id' => $type, 'name' => $name, 'code' => "code_$type", 'first_program' => self::E]);
        }
        DB::table('m_visibility')->insert(['activity_type_detail' => 21, 'role' => 32]);
        foreach ([[21, 1, '10:00'], [22, 2, '14:00'], [21, 2, '15:00']] as [$type, $half, $start]) {
            $group = DB::table('activity_group')->insertGetId(['plan' => 1, 'activity_type_detail' => $type, 'explore_group' => $half]);
            $this->activity($group, $type, $start, ['explore_group' => $half]);
        }
    }

    private function exploreHelper(int $mRole, string $label, ?int $lane): int
    {
        DB::table('m_role')->updateOrInsert(['id' => $mRole], [
            'name' => $label, 'first_program' => self::E, 'differentiation_parameter' => $lane === null ? null : 'lane',
        ]);
        $role = DB::table('event_staffing_role')->insertGetId([
            'event' => 1, 'm_role' => $mRole, 'label' => $label, 'group_label' => $lane === null ? null : 'Gruppe',
        ]);
        $person = $this->person();
        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => $role,
            'event_staffing_group' => $lane === null ? null : DB::table('event_staffing_group')->insertGetId([
                'event_staffing_role' => $role, 'group_index' => $lane,
            ]),
            'volunteer_person' => $person,
        ]);

        return $person;
    }

    private function unlock(): void
    {
        $token = (string) $this->postJson(self::BASE.'/session', ['pin' => '123456'])->assertOk()->json('token');
        $this->withHeader('X-Check-In-Token', $token);
    }

    private function setStatus(string $status, ?string $reason = null): TestResponse
    {
        return $this->putJson(self::BASE.'/team/1/status', ['status' => $status, 'reason' => $reason]);
    }

    private function flag(): bool
    {
        return (bool) DB::table('team_plan')->where('team', 1)->value('noshow');
    }

    private function event(): Event
    {
        return Event::query()->findOrFail(1);
    }

    /** @return list<array<string, ?string>> */
    private function next(int $person): array
    {
        return (new ReflectionMethod(CheckInService::class, 'nextActivitiesForHelper'))
            ->invoke(app(CheckInService::class), $this->event(), $person);
    }

    private function person(): int
    {
        return (int) DB::table('volunteer_person')->insertGetId(['first_name' => 'Kim', 'last_name' => 'Beispiel']);
    }

    private function assign(int $mRole, string $differentiation, ?int $index, ?int $person = null): int
    {
        $person ??= $this->person();
        DB::table('m_role')->updateOrInsert(['id' => $mRole], [
            'name' => "Rolle $mRole", 'first_program' => self::C, 'differentiation_parameter' => $differentiation,
        ]);
        $role = DB::table('event_staffing_role')->insertGetId(['event' => 1, 'm_role' => $mRole, 'label' => "Rolle $mRole"]);
        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => $role,
            'event_staffing_group' => $index === null ? null : DB::table('event_staffing_group')->insertGetId([
                'event_staffing_role' => $role, 'group_index' => $index,
            ]),
            'volunteer_person' => $person,
        ]);

        return $person;
    }

    private function group(int $type): int
    {
        return (int) DB::table('activity_group')->insertGetId(['plan' => 1, 'activity_type_detail' => $type]);
    }

    private function activity(int $group, int $type, string $start, array $values = []): void
    {
        DB::table('activity')->insert($values + [
            'activity_group' => $group,
            'activity_type_detail' => $type,
            'room_type' => 10,
            'start' => "2026-11-14 $start:00",
            'end' => Carbon::parse("2026-11-14 $start")->addMinutes(10)->format('Y-m-d H:i:s'),
        ]);
    }

    private function seedPlan(): void
    {
        DB::table('m_season')->insert(['id' => 1, 'year' => 2026]);
        DB::table('event')->insert([
            'id' => 1, 'name' => 'Day Event', 'slug' => 'day-event', 'season' => 1, 'date' => '2026-11-14', 'days' => 1,
            'check_in_enabled' => true, 'check_in_pin' => app(CheckInService::class)->encryptPin('123456'),
        ]);
        DB::table('m_first_program')->insert(['id' => self::C, 'name' => 'CHALLENGE', 'logo_stem' => 'fll_challenge']);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        foreach ([10 => 'Aula', 11 => 'A1', 12 => 'A2'] as $id => $name) {
            DB::table('room')->insert(['id' => $id, 'event' => 1, 'name' => $name]);
            DB::table('room_type_room')->insert(['room_type' => $id, 'room' => $id, 'event' => 1]);
        }
        foreach ([
            [self::TALK, 'Jurygespräch', [4]],
            [self::MATCH, 'Robot-Game', [5]],
            [self::LUNCH, 'Mittagessen', [4, 5, 35]],
            [self::ALLIANCE, 'Allianz', [35]],
        ] as [$id, $name, $roles]) {
            DB::table('m_activity_type_detail')->insert(['id' => $id, 'name' => $name, 'code' => "code_$id", 'first_program' => self::C]);
            foreach ($roles as $role) {
                DB::table('m_visibility')->insert(['activity_type_detail' => $id, 'role' => $role]);
            }
        }
        DB::table('team')->insert([
            ['id' => 1, 'name' => 'Alpha', 'event' => 1, 'first_program' => self::C],
            ['id' => 2, 'name' => 'Fremd', 'event' => 2, 'first_program' => self::C],
        ]);
        DB::table('team_plan')->insert(['team' => 1, 'plan' => 1, 'team_number_plan' => 1]);
    }

    private function createSchema(): void
    {
        $columns = [
            'm_season' => ['year'],
            'event' => ['name', 'slug', 'season', 'date', 'days', 'level', 'regional_partner', 'link', 'check_in_enabled', 'check_in_pin', 'check_in_text_teams', 'check_in_text_helpers'],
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
            'event_team_field' => ['event', 'field_key', 'label', 'check_in_show', 'sequence'],
            'event_volunteer_roster' => ['event', 'volunteer_person'],
            'event_volunteer_field' => ['event', 'field_key', 'label', 'check_in_show', 'sequence'],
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
