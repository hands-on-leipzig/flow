<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\EventTeamNameController;
use App\Http\Controllers\Api\EventTeamPlayersController;
use App\Models\Event;
use App\Models\Team;
use App\Models\User;
use App\Scor\ScorLifecycle;
use App\Support\TeamDataIndex;
use App\Support\TeamNameLock;
use App\Support\TeamPeopleCounts;
use App\Support\TeamPlayers;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use App\Http\Controllers\Api\EventTeamDataController;
use App\Mail\TeamDataDeadlineMail;
use App\Mail\TeamNameChangedMail;
use App\Mail\TeamPlayersChangedMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\TeamPhotoConsentSchema;
use Tests\TestCase;

class TeamPlayersApiTest extends TestCase
{
    use TeamPhotoConsentSchema;

    private const CHALLENGE_RULE = ['minAge' => 9, 'maxAge' => 16, 'referenceDate' => '2026-01-01'];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Team players API tests require sqlite.');
        }

        Carbon::setTestNow('2026-10-19');
        config(['services.draht_api.base_url' => 'http://draht.test', 'services.draht_api.key' => 'k']);
        $this->createSchema();
        $this->seedBase();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_age_helpers_count_on_reference_date(): void
    {
        $this->assertNull(TeamPlayers::ageOutOfRange('2017-01-01', self::CHALLENGE_RULE));
        $this->assertSame(8, TeamPlayers::ageOutOfRange('2017-01-02', self::CHALLENGE_RULE));
        $this->assertSame(17, TeamPlayers::ageOutOfRange('2009-01-01', self::CHALLENGE_RULE));
        $this->assertNull(TeamPlayers::ageOutOfRange(null, self::CHALLENGE_RULE));
        $this->assertNull(TeamPlayers::ageOutOfRange('2001-01-01', null));
    }

    public function test_draht_timestamps_are_read_as_berlin_calendar_days(): void
    {
        $justAfterMidnightBerlin = Carbon::create(2015, 3, 10, 0, 30, 0, 'Europe/Berlin')->getTimestamp();

        $this->assertSame('2015-03-10', TeamPlayers::birthdayYmd($justAfterMidnightBerlin));
        $this->assertNull(TeamPlayers::birthdayYmd('2015-02-30'));
    }

    public function test_show_returns_players_with_age_flags(): void
    {
        Http::fake([
            'http://draht.test/handson/flow/500/people' => Http::response((function () {
                $people = $this->peoplePayload([
                    ['firstname' => 'Ada', 'name' => 'A', 'gender' => 'f', 'birthday' => $this->ts('2014-05-05')],
                    ['firstname' => 'Ben', 'name' => 'B', 'gender' => 'M', 'birthday' => $this->ts('2008-06-01')],
                    ['firstname' => 'Cem', 'name' => 'C', 'gender' => '', 'birthday' => null],
                ]);
                $people['10']['coaches'][] = [
                    'firstname' => 'Bea',
                    'name' => 'Co',
                    'email' => 'bea@example.test',
                    'phone' => '0123',
                ];

                return $people;
            })()),
        ]);

        $response = app(EventTeamPlayersController::class)->show(Event::findOrFail(1), Team::findOrFail(1));

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame(10, $data['max_players']);
        $this->assertSame(self::CHALLENGE_RULE, $data['player_age_rule']);
        $this->assertSame(
            [
                ['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05', 'age_out_of_range' => null, 'person_key' => 'p:ada|a|2014-05-05', 'photo_consent' => null],
                ['firstname' => 'Ben', 'name' => 'B', 'gender' => 'M', 'birthday' => '2008-06-01', 'age_out_of_range' => 17, 'person_key' => 'p:ben|b|2008-06-01', 'photo_consent' => null],
                ['firstname' => 'Cem', 'name' => 'C', 'gender' => '', 'birthday' => null, 'age_out_of_range' => null, 'person_key' => 'p:cem|c|', 'photo_consent' => null],
            ],
            $data['players'],
        );
        $this->assertSame(
            [
                ['role' => 'coach', 'firstname' => 'C', 'name' => 'Coach', 'email' => '', 'phone' => '', 'person_key' => 'c:c|coach', 'photo_consent' => null],
                ['role' => 'co_coach', 'firstname' => 'Bea', 'name' => 'Co', 'email' => 'bea@example.test', 'phone' => '0123', 'person_key' => 'c:bea@example.test', 'photo_consent' => null],
            ],
            $data['coaches'],
        );

        $row = TeamDataIndex::teamPayload(Event::findOrFail(1), Team::findOrFail(1));
        $this->assertSame(3, $row['players_count']);
        $this->assertSame(1, $row['players_age_out_of_range']);
    }

    public function test_regional_partner_sets_and_reassigns_photo_consent(): void
    {
        $ada = ['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => $this->ts('2014-05-05')];
        $max = ['firstname' => 'Max', 'name' => 'M', 'gender' => 'M', 'birthday' => $this->ts('2015-02-02')];
        Http::fakeSequence('http://draht.test/handson/flow/500/people')
            ->push($this->peoplePayload([$ada]))
            ->push($this->peoplePayload([$ada]))
            ->whenEmpty(Http::response($this->peoplePayload([$max])));
        $controller = app(\App\Http\Controllers\Api\EventTeamPhotoConsentController::class);
        $event = Event::findOrFail(1);
        $team = Team::findOrFail(1);

        $set = $controller->update(Request::create('/', 'PUT', ['key' => 'p:ada|a|2014-05-05', 'status' => 'granted']), $event, $team);
        $this->assertSame(200, $set->getStatusCode());
        $this->assertSame('rp', $set->getData(true)['persons'][0]['photo_consent']['source']);

        // DRAHT now lists Max where Ada was: Ada's consent must not move to him.
        $show = app(EventTeamPlayersController::class)->show($event, $team)->getData(true);
        $this->assertNull($show['players'][0]['photo_consent']);
        $this->assertSame('Ada A', $show['photo_orphans'][0]['label']);

        $assigned = $controller->update(
            Request::create('/', 'PUT', ['orphan_key' => 'p:ada|a|2014-05-05', 'assign_to' => 'p:max|m|2015-02-02']),
            $event,
            $team,
        )->getData(true);
        $this->assertSame('granted', $assigned['persons'][0]['photo_consent']['status']);
        $this->assertSame([], $assigned['photo_orphans']);
    }

    public function test_roster_equality_ignores_blank_rows_and_gender_case(): void
    {
        $this->assertTrue(TeamPlayers::rostersEqual(
            [
                ['firstname' => 'Ada', 'name' => 'A', 'gender' => 'f', 'birthday' => '2014-05-05'],
                ['firstname' => '', 'name' => '', 'birthday' => null],
            ],
            [['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05']],
        ));
        $this->assertTrue(TeamPlayers::rostersEqual(
            [['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05', 'photo' => 'yes', 'meal' => 'vegan']],
            [['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05', 'photo' => '', 'meal' => '']],
        ));
        $this->assertFalse(TeamPlayers::rostersEqual(
            [['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05']],
            [['firstname' => 'Ben', 'name' => 'A', 'gender' => 'F', 'birthday' => '2014-05-05']],
        ));
    }

    public function test_update_sends_roster_to_draht_and_returns_updated_team(): void
    {
        Mail::fake();
        $saved = [['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => $this->ts('2008-06-01')]];
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/players' => Http::response([
                'id' => 77,
                'max_players' => 10,
                'player_age_rule' => self::CHALLENGE_RULE,
                'players' => $saved,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($this->peoplePayload($saved)),
        ]);

        $response = app(EventTeamPlayersController::class)->update(
            Request::create('/', 'PUT', ['players' => [
                ['firstname' => ' Ada ', 'name' => 'A', 'gender' => 'F', 'birthday' => '2008-06-01'],
                ['firstname' => '', 'name' => '', 'gender' => null, 'birthday' => null],
            ]]),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame(17, $data['players'][0]['age_out_of_range']);
        $this->assertSame(1, $data['team']['players_age_out_of_range']);

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT'
            && $request->url() === 'http://draht.test/handson/flow/500/teams/10/players'
            && $request->data() === ['players' => [
                ['firstname' => 'Ada', 'name' => 'A', 'gender' => 'F', 'birthday' => '2008-06-01', 'photo' => '', 'meal' => ''],
            ]]);
        $this->assertSame(0, $data['mailed']);
        Mail::assertNothingSent();
    }

    public function test_roster_change_mails_coach_and_coaches_without_member_details(): void
    {
        Mail::fake();
        config(['app.public_url' => 'https://handson.tools']);
        $saved = [['firstname' => 'Ben', 'name' => 'Neu', 'gender' => 'M', 'birthday' => $this->ts('2008-06-01')]];
        $people = $this->peoplePayload([
            ['firstname' => 'Ada', 'name' => 'Alt', 'gender' => 'F', 'birthday' => $this->ts('2014-05-05')],
        ]);
        $people['10']['coaches'] = [
            ['email' => 'Coach@Example.test', 'firstname' => 'Ada', 'name' => 'Coach'],
            ['email' => 'coach@example.test', 'firstname' => 'Ada', 'name' => 'Coach'],
            ['email' => 'cocoach@example.test', 'firstname' => 'Bea', 'name' => 'Co'],
            ['email' => 'not-an-email', 'firstname' => 'Nope'],
            ['firstname' => 'Ohne Mail'],
        ];
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/players' => Http::response([
                'id' => 77,
                'max_players' => 10,
                'player_age_rule' => self::CHALLENGE_RULE,
                'players' => $saved,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($people),
        ]);

        $response = app(EventTeamPlayersController::class)->update(
            Request::create('/', 'PUT', ['players' => [
                ['firstname' => 'Ben', 'name' => 'Neu', 'gender' => 'M', 'birthday' => '2008-06-01'],
            ]]),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $response->getData(true)['mailed']);
        Mail::assertSent(TeamPlayersChangedMail::class, 2);
        Mail::assertSent(TeamPlayersChangedMail::class, function (TeamPlayersChangedMail $mail) {
            $html = preg_replace('/data:image\/[^"\']+/', '', $mail->render()) ?? '';

            return $mail->hasTo('coach@example.test')
                && $mail->teamName === 'Team A'
                && str_starts_with($mail->flowUrl, 'https://handson.tools')
                && str_contains($html, 'Team A')
                && str_contains($html, 'Regionalpartner')
                && str_contains($html, $mail->flowUrl)
                && ! str_contains($html, 'Ada')
                && ! str_contains($html, 'Ben')
                && ! str_contains($html, '2008-06-01')
                && ! str_contains($html, '01.06.2008');
        });
        Mail::assertSent(
            TeamPlayersChangedMail::class,
            fn (TeamPlayersChangedMail $mail) => $mail->hasTo('cocoach@example.test'),
        );
    }

    public function test_update_passes_draht_rejection_as_validation_error(): void
    {
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/players' => Http::response(
                ['error' => ['code' => 400, 'message' => 'At most 10 team members allowed for this program']],
                400,
            ),
        ]);

        $response = app(EventTeamPlayersController::class)->update(
            Request::create('/', 'PUT', ['players' => []]),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('At most 10 team members allowed for this program', $response->getData(true)['error']);
    }

    public function test_update_rejects_invalid_birthday(): void
    {
        Http::fake();

        $this->expectException(ValidationException::class);
        app(EventTeamPlayersController::class)->update(
            Request::create('/', 'PUT', ['players' => [['firstname' => 'X', 'birthday' => '10.03.2015']]]),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );
    }

    public function test_team_row_exposes_coach_confirmation(): void
    {
        $payload = $this->peoplePayload([]);
        $payload['10']['players_complete'] = false;
        $payload['team_data_deadline'] = '2026-10-17';
        Http::fake([
            'http://draht.test/handson/flow/500/people' => Http::response($payload),
        ]);

        $row = TeamDataIndex::teamPayload(Event::findOrFail(1), Team::findOrFail(1));

        $this->assertFalse($row['players_complete']);
        $this->assertSame('2026-10-17', TeamPeopleCounts::breakdownForTeam(Event::findOrFail(1), 1)['team_data_deadline']);
    }

    public function test_deadline_change_mails_coaches_once(): void
    {
        Mail::fake();
        Http::fake([
            'http://draht.test/handson/flow/500/team-data-deadline' => Http::response([
                'deadline' => '2026-10-01',
                'previous' => '2026-10-17',
                'changed' => true,
                'coaches' => [
                    ['email' => 'Coach@Example.test', 'firstname' => 'Ada'],
                    ['email' => 'coach@example.test', 'firstname' => 'Ada'],
                    ['email' => 'not-an-email', 'firstname' => 'Nope'],
                ],
            ]),
        ]);

        $response = app(EventTeamDataController::class)->updateDeadline(
            Request::create('/', 'PUT', ['deadline' => '2026-10-01']),
            Event::findOrFail(1),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $response->getData(true)['mailed']);
        Mail::assertSent(TeamDataDeadlineMail::class, function (TeamDataDeadlineMail $mail) {
            return $mail->hasTo('coach@example.test')
                && $mail->deadline === '01.10.2026'
                && $mail->firstname === 'Ada'
                && $mail->forOffice === false;
        });
        Mail::assertSent(TeamDataDeadlineMail::class, function (TeamDataDeadlineMail $mail) {
            return $mail->hasTo('info@hands-on-technology.org')
                && $mail->forOffice === true
                && $mail->deadline === '01.10.2026';
        });
    }

    public function test_participant_deadline_must_be_before_event_day(): void
    {
        Mail::fake();
        Http::fake([
            'http://draht.test/handson/flow/500/team-data-deadline' => Http::response([
                'deadline' => '2026-11-13', 'previous' => '2026-11-13', 'changed' => false, 'coaches' => [],
            ]),
        ]);

        foreach (['2026-11-14', '2026-11-15'] as $tooLate) {
            try {
                app(EventTeamDataController::class)->updateDeadline(
                    Request::create('/', 'PUT', ['deadline' => $tooLate]),
                    Event::findOrFail(1),
                );
                $this->fail("Deadline {$tooLate} on or after the event day must be refused.");
            } catch (ValidationException $e) {
                $this->assertSame(
                    'Die Frist Teilnehmende muss spätestens am Tag vor der Veranstaltung liegen.',
                    $e->errors()['deadline'][0],
                );
            }
        }
        Http::assertNothingSent();

        $response = app(EventTeamDataController::class)->updateDeadline(
            Request::create('/', 'PUT', ['deadline' => '2026-11-13']),
            Event::findOrFail(1),
        );
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_unchanged_deadline_does_not_mail(): void
    {
        Mail::fake();
        Http::fake([
            'http://draht.test/handson/flow/500/team-data-deadline' => Http::response([
                'deadline' => '2026-10-17',
                'previous' => '2026-10-17',
                'changed' => false,
                'coaches' => [['email' => 'coach@example.test', 'firstname' => 'Ada']],
            ]),
        ]);

        $response = app(EventTeamDataController::class)->updateDeadline(
            Request::create('/', 'PUT', ['deadline' => '2026-10-17']),
            Event::findOrFail(1),
        );

        $this->assertFalse($response->getData(true)['changed']);
        Mail::assertNothingSent();
    }

    public function test_rename_writes_draht_then_flow(): void
    {
        Mail::fake();
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/name' => Http::response([
                'id' => 77, 'ref' => '10', 'name' => 'Robo Kids', 'previous' => 'Team A', 'changed' => true,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($this->peoplePayload([])),
        ]);

        $response = app(EventTeamNameController::class)->update(
            Request::create('/', 'PUT', ['name' => '  Robo Kids ']),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Robo Kids', $response->getData(true)['name']);
        $this->assertSame('Robo Kids', Team::findOrFail(1)->name);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT'
            && $request->url() === 'http://draht.test/handson/flow/500/teams/10/name'
            && $request->data() === ['name' => 'Robo Kids']);
    }

    public function test_rename_mails_coaches_with_old_and_new_name(): void
    {
        Mail::fake();
        config(['app.public_url' => 'https://handson.tools']);
        $people = $this->peoplePayload([]);
        $people['10']['coaches'] = [
            ['email' => 'Coach@Example.test', 'firstname' => 'Ada', 'name' => 'Coach'],
            ['email' => 'cocoach@example.test', 'firstname' => 'Bea', 'name' => 'Co'],
            ['firstname' => 'Ohne Mail'],
        ];
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/name' => Http::response([
                'id' => 77, 'ref' => '10', 'name' => 'Robo Kids', 'previous' => 'Team A', 'changed' => true,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($people),
        ]);

        $response = app(EventTeamNameController::class)->update(
            Request::create('/', 'PUT', ['name' => 'Robo Kids']),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(2, $response->getData(true)['mailed']);
        Mail::assertSent(TeamNameChangedMail::class, 2);
        Mail::assertSent(TeamNameChangedMail::class, function (TeamNameChangedMail $mail) {
            $html = preg_replace('/data:image\/[^"\']+/', '', $mail->render()) ?? '';

            return $mail->hasTo('coach@example.test')
                && $mail->envelope()->subject === 'Teamname geändert: Robo Kids'
                && str_contains($html, 'Team A')
                && str_contains($html, 'Robo Kids')
                && str_contains($html, 'Regionalpartner')
                && str_contains($html, $mail->flowUrl);
        });
    }

    public function test_unchanged_name_does_not_mail(): void
    {
        Mail::fake();
        $people = $this->peoplePayload([]);
        $people['10']['coaches'] = [['email' => 'coach@example.test', 'firstname' => 'Ada']];
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/name' => Http::response([
                'id' => 77, 'ref' => '10', 'name' => 'Team A', 'previous' => 'Team A', 'changed' => false,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($people),
        ]);

        $response = app(EventTeamNameController::class)->update(
            Request::create('/', 'PUT', ['name' => 'Team A']),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(0, $response->getData(true)['mailed']);
        Mail::assertNothingSent();
    }

    public function test_rename_keeps_flow_name_when_draht_refuses(): void
    {
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/name' => Http::response(
                ['error' => ['code' => 404, 'message' => 'Team not found in event']],
                404,
            ),
        ]);

        $response = app(EventTeamNameController::class)->update(
            Request::create('/', 'PUT', ['name' => 'Robo Kids']),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Team not found in event', $response->getData(true)['error']);
        $this->assertSame('Team A', Team::findOrFail(1)->name);
    }

    public function test_rename_rejects_blank_name_without_calling_draht(): void
    {
        Http::fake();

        try {
            app(EventTeamNameController::class)->update(
                Request::create('/', 'PUT', ['name' => '   ']),
                Event::findOrFail(1),
                Team::findOrFail(1),
            );
            $this->fail('Blank name must not pass validation.');
        } catch (ValidationException) {
            // 422 over HTTP
        }

        $this->assertSame('Team A', Team::findOrFail(1)->name);
        Http::assertNothingSent();
    }

    public function test_fixed_name_is_refused_without_calling_draht(): void
    {
        $this->fixChallengeNames();
        Http::fake();

        $response = app(EventTeamNameController::class)->update(
            $this->renameRequest('Robo Kids', admin: false),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(TeamNameLock::CHALLENGE, $response->getData(true)['error']);
        $this->assertSame('Team A', Team::findOrFail(1)->name);
        Http::assertNothingSent();
    }

    public function test_flow_admin_may_still_change_a_fixed_name(): void
    {
        $this->fixChallengeNames();
        Mail::fake();
        Http::fake([
            'http://draht.test/handson/flow/500/teams/10/name' => Http::response([
                'id' => 77, 'ref' => '10', 'name' => 'Robo Kids', 'previous' => 'Team A', 'changed' => true,
            ]),
            'http://draht.test/handson/flow/500/people' => Http::response($this->peoplePayload([])),
        ]);

        $response = app(EventTeamNameController::class)->update(
            $this->renameRequest('Robo Kids', admin: true),
            Event::findOrFail(1),
            Team::findOrFail(1),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Robo Kids', Team::findOrFail(1)->name);
        $this->assertSame(TeamNameLock::CHALLENGE, $response->getData(true)['team']['name_lock']);
    }

    public function test_team_payload_shows_no_lock_while_names_are_open(): void
    {
        $this->assertNull(TeamDataIndex::teamPayload(Event::findOrFail(1), Team::findOrFail(1))['name_lock']);
    }

    public function test_future_names_fix_with_the_first_saved_sheet_after_the_playground(): void
    {
        DB::table('m_first_program')->insert(['id' => 8, 'name' => 'FUTURE_8', 'sequence' => 3]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => 8, 'draht_id' => 501]);
        Schema::create('scor_sheet', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('kind', 16);
            $table->unsignedInteger('team');
            $table->unsignedInteger('match')->default(0);
        });
        $lock = app(TeamNameLock::class);
        $event = fn () => Event::findOrFail(1);

        // Event day, nothing saved yet: open.
        Carbon::setTestNow('2026-11-14 08:00');
        $this->assertNull($lock->reasonFor($event(), 8));

        // Saved during the playground the day before: still open.
        Carbon::setTestNow('2026-11-13 18:00');
        DB::table('scor_sheet')->insert(['event' => 1, 'kind' => 'referee', 'team' => 1, 'match' => 1]);
        $this->assertNull($lock->reasonFor($event(), 8));

        // Event day with a saved sheet: fixed, for Future only.
        Carbon::setTestNow('2026-11-14 09:00');
        $this->assertSame(TeamNameLock::FUTURE, $lock->reasonFor($event(), 8));
        $this->assertSame([8 => TeamNameLock::FUTURE], $lock->reasonsForEvent($event()));
    }

    private function fixChallengeNames(): void
    {
        $this->app->bind(TeamNameLock::class, fn ($app) => new class($app->make(ScorLifecycle::class)) extends TeamNameLock
        {
            protected function challengeCreated(Event $event): bool
            {
                return true;
            }
        });
    }

    private function renameRequest(string $name, bool $admin): Request
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $request = Request::create('/', 'PUT', ['name' => $name]);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_team_without_draht_link_is_not_found(): void
    {
        DB::table('event_program')->update(['draht_id' => null]);
        Http::fake();

        $response = app(EventTeamPlayersController::class)->show(Event::findOrFail(1), Team::findOrFail(1));

        $this->assertSame(404, $response->getStatusCode());
        Http::assertNothingSent();
    }

    private function ts(string $ymd): int
    {
        return Carbon::parse($ymd.' 12:00', 'Europe/Berlin')->getTimestamp();
    }

    /**
     * @param  list<array<string, mixed>>  $players
     * @return array<string, mixed>
     */
    private function peoplePayload(array $players): array
    {
        return [
            '10' => [
                'id' => 77,
                'name' => 'Team A',
                'program' => 2,
                'max_players' => 10,
                'player_age_rule' => self::CHALLENGE_RULE,
                'players' => $players,
                'coaches' => [['name' => 'Coach', 'firstname' => 'C']],
            ],
            'total_players' => count($players),
            'total_coaches' => 1,
        ];
    }

    private function seedBase(): void
    {
        DB::table('event')->insert([
            'id' => 1,
            'name' => 'Test',
            'slug' => 'test',
            'regional_partner' => 1,
            'level' => 1,
            'season' => 1,
            'date' => '2026-11-14',
            'days' => 1,
            'collect_meal' => false,
        ]);
        DB::table('m_first_program')->insert(['id' => 3, 'name' => 'CHALLENGE', 'sequence' => 2]);
        DB::table('event_program')->insert(['event' => 1, 'first_program' => 3, 'draht_id' => 500]);
        DB::table('team')->insert([
            'id' => 1,
            'event' => 1,
            'first_program' => 3,
            'name' => 'Team A',
            'team_number_hot' => 10,
            'organization' => 'Test School',
        ]);
    }

    private function createSchema(): void
    {
        $this->createPhotoConsentTables();
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedInteger('regional_partner')->nullable();
            $table->unsignedTinyInteger('level')->default(1);
            $table->unsignedInteger('season')->nullable();
            $table->date('date')->nullable();
            $table->unsignedTinyInteger('days')->default(1);
            $table->boolean('collect_meal')->default(true);
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('draht_id')->nullable();
            $table->unsignedInteger('contao_id')->nullable();
        });
        Schema::create('team', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->string('name');
            $table->unsignedInteger('team_number_hot')->nullable();
            $table->string('organization')->nullable();
        });
        Schema::create('event_team_field', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('field_key', 64);
            $table->string('label', 120);
            $table->string('question')->nullable();
            $table->string('type', 20);
            $table->json('options')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->boolean('public_form')->default(false);
            $table->timestamps();
        });
        Schema::create('event_team_field_value', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team');
            $table->unsignedInteger('event_team_field');
            $table->text('value');
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('event_team_photo_count', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team');
            $table->string('bucket', 16);
            $table->unsignedInteger('count')->default(0);
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('event_team_meal_count', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team');
            $table->string('meal_value', 64);
            $table->unsignedInteger('count')->default(0);
            $table->timestamp('updated_at')->nullable();
        });
    }
}
