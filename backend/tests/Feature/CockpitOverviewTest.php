<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\CockpitService;
use App\Services\EventAttentionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class CockpitOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Cockpit overview tests require sqlite.');
        }

        $this->createSchema();
        $this->truncateData();
        $this->seedCatalog();
        $this->seedEvent();
    }

    public function test_overview_places_teams_and_helpers_with_status(): void
    {
        $challengeId = FirstProgram::CHALLENGE->value;
        $teamPresent = $this->seedTeam($challengeId, 'Alpha', 'Acme', 1001);
        $teamAbsent = $this->seedTeam($challengeId, 'Beta', null, 1002);
        $helperId = $this->seedHelper('Greta', 'Guide', $challengeId, 'Juror:in');

        DB::table('check_in')->insert([
            'event' => 1,
            'subject_type' => CheckIn::SUBJECT_TEAM,
            'subject_id' => $teamPresent,
            'status' => CheckIn::STATUS_CHECKED_IN,
            'checked_in_at' => now(),
        ]);
        DB::table('check_in')->insert([
            'event' => 1,
            'subject_type' => CheckIn::SUBJECT_TEAM,
            'subject_id' => $teamAbsent,
            'status' => CheckIn::STATUS_NO_SHOW,
        ]);

        $state = app(CheckInService::class)->overviewAttendance($this->event());

        $this->assertCount(1, $state['scopes']);
        $scope = $state['scopes'][0];
        $this->assertSame('program', $scope['kind']);
        $this->assertSame($challengeId, $scope['program_id']);
        $this->assertSame('Challenge', $scope['label']);

        $this->assertSame(['Alpha (1001)', 'Beta (1002)'], array_column($scope['teams'], 'label'));
        $this->assertNull($scope['teams'][0]['subtitle']);
        $this->assertSame(CheckIn::STATUS_CHECKED_IN, $scope['teams'][0]['status']);
        $this->assertSame(CheckIn::STATUS_NO_SHOW, $scope['teams'][1]['status']);

        $this->assertCount(1, $scope['helper_buckets']);
        $this->assertSame('Juror:in', $scope['helper_buckets'][0]['label']);
        $this->assertSame($helperId, $scope['helper_buckets'][0]['people'][0]['id']);
        $this->assertSame('Greta Guide', $scope['helper_buckets'][0]['people'][0]['label']);
        $this->assertNull($scope['helper_buckets'][0]['people'][0]['subtitle']);
        $this->assertNull($scope['helper_buckets'][0]['people'][0]['status']);
    }

    public function test_search_returns_both_staffed_helpers_with_the_same_email(): void
    {
        $challengeId = FirstProgram::CHALLENGE->value;
        $anna = $this->seedHelper('Anna', 'Alpha', $challengeId, 'Juror:in', 'shared@example.com');
        $berta = $this->seedHelper('Berta', 'Beta', $challengeId, 'Schiedsrichter', 'shared@example.com');

        $hits = app(CheckInService::class)->search($this->event(), 'shared@example.com');
        $helperHits = array_values(array_filter(
            $hits,
            fn (array $hit) => ($hit['subject_type'] ?? '') === CheckIn::SUBJECT_VOLUNTEER,
        ));

        $this->assertCount(2, $helperHits);
        $this->assertEqualsCanonicalizing([$anna, $berta], array_column($helperHits, 'subject_id'));
    }

    public function test_overview_endpoint_requires_cockpit_token(): void
    {
        $this->getJson('/api/cockpit/day-event/overview')->assertUnauthorized();
    }

    public function test_overview_endpoint_returns_scopes(): void
    {
        $this->seedTeam(FirstProgram::CHALLENGE->value, 'Alpha', null, 42);
        $token = (string) $this->postJson('/api/cockpit/day-event/session', ['pin' => '654321'])->json('token');

        $this->withHeader('X-Cockpit-Token', $token)
            ->getJson('/api/cockpit/day-event/overview')
            ->assertOk()
            ->assertJsonPath('scopes.0.teams.0.label', 'Alpha (42)');
    }

    public function test_no_show_from_the_team_list_counts_in_check_in_and_survives_a_reset(): void
    {
        [$team, $other] = $this->seedPlannedTeams();
        $this->asEventUser();
        $service = app(CheckInService::class);
        $service->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $team, ['status' => CheckIn::STATUS_CHECKED_IN], 'Check-In');

        $this->putJson('/api/events/1/teams', ['id' => $team, 'noshow' => 1])->assertOk();

        $this->assertSame([CheckIn::STATUS_NO_SHOW, null], $this->teamStatuses());
        $this->assertSame(0, $service->overview($this->event())['totals']['teams_checked_in']);
        $this->assertSame(CheckIn::STATUS_NO_SHOW, $service->search($this->event(), 'alpha')[0]['status']);
        $this->assertSame($team, $service->roster($this->event(), 'teams')['sections'][1]['groups'][0]['items'][0]['subject_id']);

        $service->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $other, ['status' => CheckIn::STATUS_NO_SHOW, 'reason' => 'Stau', 'reported_by' => 'Telefon'], 'Check-In');
        $service->resetRecords($this->event());

        $this->assertSame([true, false], $this->planFlags(), 'Only the no-show set on the day is taken back.');
        $this->assertSame([CheckIn::STATUS_NO_SHOW, null], $this->teamStatuses());

        $this->putJson('/api/events/1/teams', ['id' => $team, 'noshow' => 0])->assertOk();
        $this->assertSame([null, null], $this->teamStatuses());
    }

    public function test_no_show_from_check_in_reaches_the_plan_and_can_be_lifted_in_the_team_list(): void
    {
        [$team] = $this->seedPlannedTeams();
        $this->asEventUser();
        $service = app(CheckInService::class);

        $service->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $team, ['status' => CheckIn::STATUS_NO_SHOW, 'reason' => 'Krank', 'reported_by' => 'Mail'], 'Check-In');
        $this->assertSame([true, false], $this->planFlags());

        $this->putJson('/api/events/1/teams', ['id' => $team, 'noshow' => 0])->assertOk();
        $this->assertSame([false, false], $this->planFlags());
        $this->assertSame([null, null], $this->teamStatuses());
        $this->assertSame(0, CheckIn::query()->count());

        // A note is kept when the no-show is taken back.
        $service->updateNote($this->event(), CheckIn::SUBJECT_TEAM, $team, 'Notiz');
        $service->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $team, ['status' => CheckIn::STATUS_NO_SHOW, 'reason' => 'Krank', 'reported_by' => 'Mail'], 'Check-In');
        $this->putJson('/api/events/1/teams', ['id' => $team, 'noshow' => 0])->assertOk();
        $this->assertSame([null, null], $this->teamStatuses());
        $this->assertSame(['open', 'Notiz', null], array_values(
            CheckIn::query()->sole()->only(['status', 'reception_note', 'no_show_reason'])
        ));
    }

    public function test_cockpit_sets_and_lifts_no_show_for_teams_and_volunteers(): void
    {
        [$team] = $this->seedPlannedTeams();
        $helper = $this->seedHelper('Greta', 'Guide', FirstProgram::CHALLENGE->value, 'Juror:in');
        DB::table('volunteer_person')->update(['mobile' => '0170 1']);
        $this->asEventUser();
        $base = '/api/events/1/cockpit/subjects';

        $this->putJson("$base/team/$team/status", ['status' => 'no_show'])->assertOk();
        $this->putJson("$base/volunteer/$helper/status", ['status' => 'no_show'])->assertOk();
        $this->assertSame([true, false], $this->planFlags());
        $this->getJson('/api/events/1/cockpit/overview')
            ->assertOk()
            ->assertJsonPath('scopes.0.teams.0.status', CheckIn::STATUS_NO_SHOW)
            ->assertJsonPath('scopes.0.helper_buckets.0.people.0.status', CheckIn::STATUS_NO_SHOW);
        $this->getJson("$base/volunteer/$helper/contacts")->assertOk()->assertJsonPath('contacts.0.mobile', '0170 1');
        $this->getJson('/api/events/1/cockpit/phonebook?q=greta')
            ->assertOk()
            ->assertJsonPath('contacts.0.subject_type', CheckIn::SUBJECT_VOLUNTEER)
            ->assertJsonPath('contacts.0.subject_id', $helper);

        $this->putJson("$base/team/$team/status", ['status' => 'open'])->assertOk();
        $this->putJson("$base/volunteer/$helper/status", ['status' => 'open'])->assertOk();
        $this->assertSame([false, false], $this->planFlags());
        $this->assertSame(0, CheckIn::query()->count());
        app(CheckInService::class)->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $team, ['status' => CheckIn::STATUS_CHECKED_IN], 'Check-In');
        $this->getJson('/api/events/1/cockpit/attendance-totals')
            ->assertOk()
            ->assertJsonPath('totals.teams_checked_in', 1)
            ->assertJsonPath('totals.teams_total', 2);
    }

    public function test_the_app_calls_and_sets_the_status_with_a_pin_session(): void
    {
        [$team] = $this->seedPlannedTeams();
        $foreign = (int) DB::table('team')->insertGetId(['name' => 'Fremd', 'event' => 2, 'first_program' => FirstProgram::CHALLENGE->value]);
        $helper = $this->seedHelper('Greta', 'Guide', FirstProgram::CHALLENGE->value, 'Juror:in');
        DB::table('volunteer_person')->update(['mobile' => '0170 1']);
        $this->mock(EventAttentionService::class)->shouldReceive('updateEventAttentionStatus');
        $base = '/api/cockpit/day-event';

        $this->getJson("$base/attendance-totals")->assertUnauthorized();
        $this->getJson("$base/subjects/team/$team/contacts")->assertUnauthorized();
        $this->putJson("$base/subjects/team/$team/status", ['status' => 'no_show'])->assertUnauthorized();
        $this->assertSame([false, false], $this->planFlags());

        $token = (string) $this->postJson("$base/session", ['pin' => '654321'])->json('token');
        $this->withHeader('X-Cockpit-Token', $token);
        $this->getJson("$base/subjects/volunteer/$helper/contacts")->assertOk()->assertJsonPath('contacts.0.mobile', '0170 1');
        $this->putJson("$base/subjects/team/$team/status", ['status' => 'no_show', 'reason' => 'Bus defekt', 'reported_by' => 'Coach Alex'])->assertOk();
        $listed = $this->getJson("$base/overview")->assertOk()->json('scopes.0.teams.0');
        $this->assertSame(['Bus defekt', 'Coach Alex'], [$listed['no_show_reason'], $listed['no_show_source']]);
        $this->assertSame([true, false], $this->planFlags());
        $this->putJson("$base/subjects/team/$team/status", ['status' => 'checked_in'])->assertOk();
        $this->assertSame([false, false], $this->planFlags());
        $this->getJson("$base/attendance-totals")->assertOk()->assertJsonPath('totals.teams_checked_in', 1);

        $this->putJson("$base/subjects/team/$team/status", ['status' => 'quatsch'])->assertUnprocessable();
        $this->putJson("$base/subjects/team/$foreign/status", ['status' => 'no_show'])->assertNotFound();
        $this->getJson("$base/subjects/team/$foreign/contacts")->assertNotFound();
    }

    public function test_cockpit_switches_between_all_three_states(): void
    {
        [$team] = $this->seedPlannedTeams();
        $helper = $this->seedHelper('Greta', 'Guide', FirstProgram::CHALLENGE->value, 'Juror:in');
        $this->asEventUser();
        $set = fn (string $type, int $id, string $status) => $this
            ->putJson("/api/events/1/cockpit/subjects/$type/$id/status", ['status' => $status]);

        foreach (['checked_in', 'no_show', 'checked_in', 'open', 'no_show', 'open', 'checked_in'] as $status) {
            $expected = $status === 'open' ? null : $status;
            $set('team', $team, $status)->assertOk()->assertJsonPath('status', $expected);
            $set('volunteer', $helper, $status)->assertOk();
            $this->assertSame([$expected, null], $this->teamStatuses());
            $this->assertSame([$status === 'no_show', false], $this->planFlags());
            $this->assertSame($status === 'open' ? 0 : 2, CheckIn::query()->count());
        }

        // Marked in the team list: the Cockpit can check the team in directly.
        $set('team', $team, 'open')->assertOk();
        $this->putJson('/api/events/1/teams', ['id' => $team, 'noshow' => 1])->assertOk();
        $set('team', $team, 'checked_in')->assertOk();
        $this->assertSame([CheckIn::STATUS_CHECKED_IN, null], $this->teamStatuses());
        $this->assertSame([false, false], $this->planFlags());

        // The note survives a change, and the same state again keeps the check-in time.
        $record = CheckIn::query()->where('subject_type', CheckIn::SUBJECT_TEAM)->firstOrFail();
        $record->update(['reception_note' => 'Notiz', 'checked_in_at' => '2026-01-01 08:00:00']);
        $set('team', $team, 'checked_in')->assertOk();
        $this->assertSame('2026-01-01 08:00:00', $record->refresh()->checked_in_at->format('Y-m-d H:i:s'));
        $set('team', $team, 'no_show')->assertOk();
        $set('team', $team, 'checked_in')->assertOk();
        $this->assertSame('Notiz', CheckIn::query()->where('subject_type', CheckIn::SUBJECT_TEAM)->value('reception_note'));

        $set('team', $team, 'quatsch')->assertUnprocessable();
    }

    public function test_cockpit_keeps_reason_of_an_existing_no_show_and_rejects_foreign_subjects(): void
    {
        [$team] = $this->seedPlannedTeams();
        $foreign = (int) DB::table('team')->insertGetId(['name' => 'Fremd', 'event' => 2, 'first_program' => FirstProgram::CHALLENGE->value]);
        $this->asEventUser();
        app(CheckInService::class)->setStatus($this->event(), CheckIn::SUBJECT_TEAM, $team, ['status' => CheckIn::STATUS_NO_SHOW, 'reason' => 'Krank', 'reported_by' => 'Mail'], 'Check-In');

        $this->putJson("/api/events/1/cockpit/subjects/team/$team/status", ['status' => 'no_show'])->assertOk();
        $this->assertSame('Krank', CheckIn::query()->value('no_show_reason'));

        $this->putJson("/api/events/1/cockpit/subjects/team/$foreign/status", ['status' => 'no_show'])->assertNotFound();
        $this->getJson("/api/events/1/cockpit/subjects/team/$foreign/contacts")->assertNotFound();
        $this->getJson('/api/events/2/cockpit/overview')->assertForbidden();
    }

    /** @return array{0: int, 1: int} */
    private function seedPlannedTeams(): array
    {
        $teams = [
            $this->seedTeam(FirstProgram::CHALLENGE->value, 'Alpha', null, 1),
            $this->seedTeam(FirstProgram::CHALLENGE->value, 'Beta', null, 2),
        ];
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        foreach ($teams as $index => $team) {
            DB::table('team_plan')->insert(['team' => $team, 'plan' => 1, 'team_number_plan' => $index + 1]);
        }

        return $teams;
    }

    private function asEventUser(): void
    {
        DB::table('event')->insert(['id' => 2, 'name' => 'Other']);
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->mock(EventAttentionService::class)->shouldReceive('updateEventAttentionStatus');
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn(false);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => $id === 1);
        $this->actingAs($user);
    }

    /** @return list<bool> */
    private function planFlags(): array
    {
        return DB::table('team_plan')->orderBy('team')->pluck('noshow')->map(fn ($flag) => (bool) $flag)->all();
    }

    /** @return list<string|null> */
    private function teamStatuses(): array
    {
        return array_column(app(CheckInService::class)->overviewAttendance($this->event())['scopes'][0]['teams'], 'status');
    }

    private function event(): Event
    {
        return Event::query()->findOrFail(1);
    }

    private function seedTeam(int $programId, string $name, ?string $org, int $hot): int
    {
        return (int) DB::table('team')->insertGetId([
            'name' => $name,
            'event' => 1,
            'first_program' => $programId,
            'organization' => $org,
            'team_number_hot' => $hot,
        ]);
    }

    private function seedHelper(string $first, string $last, int $programId, string $roleLabel, ?string $email = null): int
    {
        $personId = (int) DB::table('volunteer_person')->insertGetId([
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'regional_partner' => 1,
        ]);

        $mRoleId = (int) DB::table('m_role')->insertGetId([
            'name' => $roleLabel,
            'first_program' => $programId,
            'sequence' => 1,
        ]);

        $roleId = (int) DB::table('event_staffing_role')->insertGetId([
            'event' => 1,
            'm_role' => $mRoleId,
            'label' => $roleLabel,
        ]);

        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => $roleId,
            'volunteer_person' => $personId,
        ]);

        return $personId;
    }

    private function seedCatalog(): void
    {
        DB::table('m_first_program')->insert([
            [
                'id' => FirstProgram::CHALLENGE->value,
                'name' => 'CHALLENGE',
                'display_name' => 'Challenge',
                'letter' => 'C',
                'sequence' => 2,
                'logo_stem' => 'fll_challenge',
            ],
        ]);
    }

    private function seedEvent(): void
    {
        $month = (int) date('n');
        $year = (int) date('Y');
        DB::table('m_season')->insert(['id' => 1, 'year' => $month <= 4 ? $year - 1 : $year]);
        DB::table('regional_partner')->insert(['id' => 1, 'name' => 'RP']);

        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Day Event',
            'slug' => 'day-event',
            'level' => 1,
            'season' => 1,
            'date' => date('Y-m-d'),
            'days' => 1,
            'cockpit_enabled' => true,
            'cockpit_pin' => app(CockpitService::class)->encryptPin('654321'),
        ]);
    }

    private function truncateData(): void
    {
        foreach ([
            'check_in',
            'event_staffing_assignment',
            'event_staffing_group',
            'event_staffing_role',
            'volunteer_person',
            'm_role',
            'team_plan',
            'team',
            'plan',
            'event_program',
            'event',
            'm_first_program',
            'm_season',
            'regional_partner',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('check_in');
        Schema::dropIfExists('event_staffing_assignment');
        Schema::dropIfExists('event_staffing_group');
        Schema::dropIfExists('event_staffing_role');
        Schema::dropIfExists('volunteer_person');
        Schema::dropIfExists('m_role');
        Schema::dropIfExists('team_plan');
        Schema::dropIfExists('team');
        Schema::dropIfExists('plan');
        Schema::dropIfExists('event_program');
        Schema::dropIfExists('event');
        Schema::dropIfExists('m_first_program');
        Schema::dropIfExists('m_season');
        Schema::dropIfExists('regional_partner');

        Schema::create('m_season', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('year');
        });

        Schema::create('regional_partner', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name', 50);
            $table->string('display_name')->nullable();
            $table->string('letter', 10)->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->string('logo_stem')->nullable();
        });

        Schema::create('event', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedInteger('level')->nullable();
            $table->unsignedInteger('season')->nullable();
            $table->date('date')->nullable();
            $table->unsignedInteger('days')->nullable();
            $table->boolean('cockpit_enabled')->default(false);
            $table->text('cockpit_pin')->nullable();
            $table->string('link')->nullable();
        });

        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('draht_id')->nullable();
        });

        Schema::create('team', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->string('organization')->nullable();
            $table->string('location')->nullable();
            $table->integer('team_number_hot')->nullable();
        });

        Schema::create('plan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
        });

        Schema::create('team_plan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team');
            $table->unsignedInteger('plan');
            $table->integer('team_number_plan')->nullable();
            $table->boolean('noshow')->default(false);
        });

        Schema::dropIfExists('room');
        Schema::create('room', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('name');
            $table->unsignedInteger('sequence')->nullable();
        });

        Schema::dropIfExists('plan_param_value');
        Schema::dropIfExists('m_parameter');
        Schema::create('m_parameter', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('value')->nullable();
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });

        Schema::create('m_role', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('sequence')->nullable();
        });

        Schema::create('volunteer_person', function (Blueprint $table) {
            $table->increments('id');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('mobile')->nullable();
            $table->string('organization')->nullable();
            $table->unsignedInteger('regional_partner')->nullable();
        });

        Schema::create('event_staffing_role', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('m_role')->nullable();
            $table->string('label')->nullable();
            $table->string('group_label')->nullable();
        });

        Schema::create('event_staffing_group', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event_staffing_role');
            $table->unsignedInteger('group_index')->nullable();
        });

        Schema::create('event_staffing_assignment', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event_staffing_role');
            $table->unsignedInteger('event_staffing_group')->nullable();
            $table->unsignedInteger('volunteer_person');
        });

        Schema::create('check_in', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('subject_type');
            $table->unsignedInteger('subject_id');
            $table->string('status')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->text('reception_note')->nullable();
            $table->string('no_show_reason')->nullable();
            $table->string('no_show_source')->nullable();
            $table->timestamps();
        });
    }
}
