<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Mail\PublicOtpMail;
use App\Models\EventTeamField;
use App\Services\PublicFormOtpService;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TeamPhotoConsentSchema;
use Tests\TestCase;

class TeamPublicFormTest extends TestCase
{
    use TeamPhotoConsentSchema;

    private string $privatePem = '';

    private string $publicKeyRelativePath = 'storage/framework/testing/oauth-public.pem';

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Team public form tests require sqlite.');
        }

        Carbon::setTestNow('2026-09-02');
        Cache::flush();
        $this->createSchema();
        $this->truncateData();
        $this->seedSeason();
        $this->seedBase();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_lookup_returns_404_when_flag_off(): void
    {
        DB::table('event')->where('id', 1)->update(['public_team_data_entry' => false]);
        $this->mockPeople();
        $controller = app(\App\Http\Controllers\Api\TeamPublicFormController::class);

        try {
            $controller->lookup(
                \Illuminate\Http\Request::create('/api/public-team-form/test/lookup', 'GET', ['email' => 'coach@example.com']),
                'test',
            );
            $this->fail('Expected not found exception.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_lookup_returns_404_when_not_coach(): void
    {
        $this->mockPeople();
        $controller = app(\App\Http\Controllers\Api\TeamPublicFormController::class);

        try {
            $controller->lookup(
                $this->teamFormRequest('/api/public-team-form/test/lookup', ['email' => 'stranger@example.com']),
                'test',
            );
            $this->fail('Expected not found exception.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_lookup_single_team_includes_form(): void
    {
        $this->mockPeople();

        $response = $this->withTeamOtp()->getJson('/api/public-team-form/test/lookup?email=coach@example.com');
        $response->assertOk();
        $response->assertJsonCount(1, 'teams');
        $response->assertJsonPath('teams.0.name', 'Team A');
        $response->assertJsonPath('form.team.people_count', 3);
        $this->assertNotNull(collect($response->json('form.columns'))->firstWhere('key', 'photo_consent'));
    }

    public function test_form_shows_the_question_or_else_the_label(): void
    {
        $this->mockPeople();
        $base = ['event' => 1, 'type' => 'text', 'options' => null, 'public_form' => true];
        EventTeamField::create($base + ['field_key' => 'eve', 'label' => 'Vorabend', 'question' => 'Kommt ihr am Vorabend?', 'sequence' => 1]);
        EventTeamField::create($base + ['field_key' => 'note', 'label' => 'Anmerkung', 'sequence' => 2]);

        $response = $this->withTeamOtp()->getJson('/api/public-team-form/test/lookup?email=coach@example.com')->assertOk();

        $labels = collect($response->json('form.columns'))->pluck('label', 'key');
        $this->assertSame('Kommt ihr am Vorabend?', $labels['custom:eve']);
        $this->assertSame('Anmerkung', $labels['custom:note']);
        $this->assertSame('Fotoerlaubnis', $labels['photo_consent']);
    }

    public function test_lookup_multi_team_omits_form_until_team_endpoint(): void
    {
        DB::table('team')->insert([
            'id' => 2,
            'event' => 1,
            'first_program' => 1,
            'name' => 'Team B',
            'team_number_hot' => 20,
            'organization' => 'Other',
        ]);
        $this->mockPeople([
            10 => [
                'coaches' => [['email' => 'coach@example.com']],
                'players' => [['email' => 'p1@example.com'], ['email' => 'p2@example.com']],
            ],
            20 => [
                'coaches' => [['email' => 'Coach@example.com']],
                'players' => [],
            ],
        ]);

        $lookup = $this->withTeamOtp()->getJson('/api/public-team-form/test/lookup?email=coach@example.com');
        $lookup->assertOk();
        $lookup->assertJsonCount(2, 'teams');
        $this->assertArrayNotHasKey('form', $lookup->json());

        $team = $this->withTeamOtp()->getJson('/api/public-team-form/test/team/1?email=coach@example.com');
        $team->assertOk();
        $team->assertJsonPath('form.team.id', 1);
    }

    public function test_save_rejects_meal_sum_mismatch_and_non_public_custom(): void
    {
        $this->mockPeople();
        EventTeamField::create([
            'event' => 1,
            'field_key' => 'note',
            'label' => 'Note',
            'type' => 'text',
            'options' => null,
            'sequence' => 1,
            'public_form' => false,
        ]);

        $badSum = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'meals' => ['standard' => 1, 'vegetarisch' => 0, 'vegan' => 0, 'keine' => 0],
        ]);
        $badSum->assertStatus(422);

        $badCustom = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'custom' => ['note' => 'x'],
        ]);
        $badCustom->assertStatus(422);
    }

    public function test_save_happy_path(): void
    {
        $this->mockPeople();
        EventTeamField::create([
            'event' => 1,
            'field_key' => 'note',
            'label' => 'Note',
            'type' => 'text',
            'options' => null,
            'sequence' => 1,
            'public_form' => true,
        ]);

        $response = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consent' => ['unknown' => 0, 'yes' => 2, 'no' => 1],
            'meals' => ['standard' => 2, 'vegetarisch' => 1, 'vegan' => 0, 'keine' => 0],
            'custom' => ['note' => 'Hallo'],
        ]);
        $response->assertOk();
        // Public save ignores photo_consent (organizer-only); defaults remain.
        $response->assertJsonPath('form.photo_consent.yes', 0);
        $response->assertJsonPath('form.meals.standard', 2);
        $response->assertJsonPath('form.custom.note', 'Hallo');
        $this->assertDatabaseMissing('event_team_photo_count', ['team' => 1, 'bucket' => 'yes']);
    }

    public function test_save_ignores_photo_consent_payload(): void
    {
        $this->mockPeople();

        $response = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consent' => ['unknown' => 0, 'yes' => 3, 'no' => 0],
        ]);
        $response->assertOk();
        $response->assertJsonPath('form.photo_consent.yes', 0);
        $this->assertDatabaseMissing('event_team_photo_count', ['team' => 1, 'bucket' => 'yes']);
    }

    public function test_coach_sets_photo_consent_per_person(): void
    {
        $this->mockPeople($this->namedPeople());

        $lookup = $this->withTeamOtp()->getJson('/api/public-team-form/test/lookup?email=coach@example.com');
        $lookup->assertOk();
        $this->assertSame(
            ['p:ada|a|2014-05-05', 'p:ben|b|2013-01-01', 'c:coach@example.com'],
            array_column($lookup->json('form.persons'), 'key'),
        );
        $lookup->assertJsonPath('form.persons.0.photo_consent', null);

        $save = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consents' => [
                ['key' => 'p:ada|a|2014-05-05', 'status' => 'granted'],
                ['key' => 'c:coach@example.com', 'status' => 'denied'],
            ],
        ]);
        $save->assertOk();
        $save->assertJsonPath('form.persons.0.photo_consent.status', 'granted');
        $save->assertJsonPath('form.persons.0.photo_consent.source', 'coach');
        $save->assertJsonPath('form.persons.2.photo_consent.status', 'denied');
        $save->assertJsonPath('form.photo_consent', ['unknown' => 1, 'yes' => 1, 'no' => 1]);

        $cleared = $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consents' => [['key' => 'p:ada|a|2014-05-05', 'status' => null]],
        ]);
        $cleared->assertOk();
        $cleared->assertJsonPath('form.persons.0.photo_consent', null);
    }

    public function test_coach_cannot_answer_for_strangers_or_overwrite_a_document(): void
    {
        $this->mockPeople($this->namedPeople());

        $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consents' => [['key' => 'p:someone|else|', 'status' => 'granted']],
        ])->assertStatus(422);

        DB::table('event_team_photo_consent')->insert([
            'team' => 1,
            'person_kind' => 'player',
            'person_key' => 'p:ben|b|2013-01-01',
            'person_label' => 'Ben B',
            'status' => 'granted',
            'source' => 'document',
            'document' => 5,
        ]);
        $this->withTeamOtp()->postJson('/api/public-team-form/test/save', [
            'email' => 'coach@example.com',
            'team' => 1,
            'photo_consents' => [['key' => 'p:ben|b|2013-01-01', 'status' => 'denied']],
        ])->assertStatus(422);
        $this->assertDatabaseHas('event_team_photo_consent', ['person_key' => 'p:ben|b|2013-01-01', 'status' => 'granted']);
    }

    public function test_meal_answers_from_draht_become_team_meal_counts_once(): void
    {
        $people = $this->namedPeople();
        $people[10]['players'][0]['meal'] = 'vegan';
        $people[10]['players'][1]['meal'] = 'standard';
        $this->mockPeople($people);

        $lookup = $this->withTeamOtp()->getJson('/api/public-team-form/test/lookup?email=coach@example.com');
        $lookup->assertOk();
        $lookup->assertJsonPath('form.meals.vegan', 1);
        $lookup->assertJsonPath('form.meals.standard', 1);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function namedPeople(): array
    {
        return [
            10 => [
                'coaches' => [['firstname' => 'Cora', 'name' => 'Coach', 'email' => 'coach@example.com']],
                'players' => [
                    ['firstname' => 'Ada', 'name' => 'A', 'birthday' => '2014-05-05'],
                    ['firstname' => 'Ben', 'name' => 'B', 'birthday' => '2013-01-01'],
                ],
            ],
        ];
    }

    public function test_otp_mail_is_not_sent_without_tester_on_non_prod(): void
    {
        $this->mockPeople();
        Mail::fake();

        $this->postJson('/api/public-team-form/test/otp', [
            'email' => 'stranger@example.com',
        ])->assertOk();
        Mail::assertNothingSent();

        $this->postJson('/api/public-team-form/test/otp', [
            'email' => 'coach@example.com',
        ])->assertOk();
        Mail::assertNothingSent();
    }

    public function test_otp_mail_goes_to_tester_on_non_prod(): void
    {
        $this->mockPeople();
        $this->installKeycloakKey();
        Mail::fake();

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-team-form/test/otp', [
                'email' => 'stranger@example.com',
            ])
            ->assertOk();
        Mail::assertNothingSent();

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-team-form/test/otp', [
                'email' => 'coach@example.com',
            ])
            ->assertOk();
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('tester@example.com')
                && $mail->intendedEmail === 'coach@example.com'
                && $mail->eventName === 'Explore Event Test';
        });
        Mail::assertNotSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('coach@example.com');
        });
    }

    public function test_otp_verify_uses_code_mailed_to_tester(): void
    {
        $this->mockPeople();
        $this->installKeycloakKey();
        Mail::fake();

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-team-form/test/otp', [
                'email' => 'coach@example.com',
            ])
            ->assertOk();

        $code = null;
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) use (&$code) {
            $code = $mail->code;

            return $mail->hasTo('tester@example.com');
        });

        $token = $this->postJson('/api/public-team-form/test/otp/verify', [
            'email' => 'coach@example.com',
            'code' => $code,
        ])->assertOk()->json('token');

        $this->assertIsString($token);
        $this->withHeader(PublicFormOtpService::TOKEN_HEADER, $token)
            ->getJson('/api/public-team-form/test/lookup?email=coach@example.com')
            ->assertOk()
            ->assertJsonPath('teams.0.name', 'Team A');
    }

    public function test_otp_mail_goes_to_coach_on_production(): void
    {
        config(['app.env' => 'production']);
        $this->mockPeople();
        Mail::fake();

        $this->postJson('/api/public-team-form/test/otp', [
            'email' => 'coach@example.com',
        ])->assertOk();
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('coach@example.com')
                && $mail->intendedEmail === null
                && $mail->eventName === 'Explore Event Test';
        });
    }

    public function test_for_coach_returns_the_event_form_for_a_draht_event(): void
    {
        $this->mockPeople();
        $this->installKeycloakKey();

        $this->withHeaders($this->ssoBearer('coach@example.com'))
            ->getJson('/api/public-team-form/for-coach?draht_event=665')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('slug', 'test')
            ->assertJsonPath('forms.0.team.name', 'Team A');

        $this->withHeaders($this->ssoBearer('coach@example.com'))
            ->getJson('/api/public-team-form/for-coach?draht_event=999')
            ->assertOk()
            ->assertJsonPath('enabled', false);
    }

    public function test_keycloak_token_unlocks_lookup_without_otp(): void
    {
        $this->mockPeople();
        $this->installKeycloakKey();

        $this->withHeaders($this->ssoBearer('coach@example.com'))
            ->getJson('/api/public-team-form/test/lookup?email=coach@example.com')
            ->assertOk()
            ->assertJsonPath('teams.0.name', 'Team A');

        $this->withHeaders($this->ssoBearer('coach@example.com'))
            ->getJson('/api/public-team-form/test/lookup?email=stranger@example.com')
            ->assertStatus(401);
    }

    private function withTeamOtp(string $email = 'coach@example.com'): static
    {
        $token = app(PublicFormOtpService::class)->issueVerifiedSession(
            PublicFormOtpService::PURPOSE_TEAM,
            1,
            strtolower($email),
        );

        return $this->withHeader(PublicFormOtpService::TOKEN_HEADER, $token);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function teamFormRequest(string $uri, array $query): Request
    {
        $request = Request::create($uri, 'GET', $query);
        $email = strtolower(trim((string) ($query['email'] ?? '')));
        if ($email !== '') {
            $request->headers->set(
                PublicFormOtpService::TOKEN_HEADER,
                app(PublicFormOtpService::class)->issueVerifiedSession(
                    PublicFormOtpService::PURPOSE_TEAM,
                    1,
                    $email,
                ),
            );
        }

        return $request;
    }

    /**
     * @param  array<int|string, mixed>|null  $people
     */
    private function mockPeople(?array $people = null): void
    {
        $payload = $people ?? [
            10 => [
                'coaches' => [['email' => 'coach@example.com']],
                'players' => [['email' => 'p1@example.com'], ['email' => 'p2@example.com']],
            ],
        ];

        $this->mock(DrahtController::class, function ($mock) use ($payload) {
            $mock->shouldReceive('getPeople')->andReturn(new JsonResponse($payload));
        });
    }

    private function seedSeason(): void
    {
        if (DB::table('m_season')->count() === 0) {
            DB::table('m_season')->insert([
                'id' => 1,
                'year' => 2026,
            ]);
        }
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
            'date' => '2026-09-02',
            'days' => 1,
            'collect_meal' => true,
            'public_team_data_entry' => true,
        ]);
        DB::table('m_first_program')->insert([
            'id' => 1,
            'name' => 'EXPLORE',
            'sequence' => 1,
        ]);
        DB::table('event_program')->insert([
            'event' => 1,
            'first_program' => 1,
            'draht_id' => 665,
        ]);
        DB::table('team')->insert([
            'id' => 1,
            'event' => 1,
            'first_program' => 1,
            'name' => 'Team A',
            'team_number_hot' => 10,
            'organization' => 'Test School',
        ]);
        foreach ([
            ['standard', 'Standard', 1],
            ['vegetarisch', 'Vegetarisch', 2],
            ['vegan', 'Vegan', 3],
            ['keine', 'Keine', 4],
        ] as [$value, $label, $sequence]) {
            DB::table('event_volunteer_meal_option')->insert([
                'event' => 1,
                'value' => $value,
                'label' => $label,
                'sequence' => $sequence,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function truncateData(): void
    {
        foreach ([
            'event_team_photo_consent',
            'event_team_roster_snapshot',
            'event_team_photo_count',
            'event_team_meal_count',
            'event_team_field_value',
            'event_team_field',
            'event_volunteer_meal_option',
            'event_program',
            'm_first_program',
            'team',
            'event',
            'm_season',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function createSchema(): void
    {
        $this->createPhotoConsentTables();
        if (! Schema::hasTable('m_season')) {
            Schema::create('m_season', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->unsignedSmallInteger('year');
            });
        }
        if (! Schema::hasTable('event')) {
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
                $table->boolean('public_team_data_entry')->default(false);
            });
        } elseif (! Schema::hasColumn('event', 'public_team_data_entry')) {
            Schema::table('event', function (Blueprint $table) {
                $table->boolean('public_team_data_entry')->default(false);
            });
        }
        if (! Schema::hasTable('m_first_program')) {
            Schema::create('m_first_program', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('name')->nullable();
                $table->unsignedSmallInteger('sequence')->default(0);
            });
        }
        if (! Schema::hasTable('event_program')) {
            Schema::create('event_program', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('first_program')->nullable();
                $table->unsignedInteger('draht_id')->nullable();
            });
        } elseif (! Schema::hasColumn('event_program', 'draht_id')) {
            Schema::table('event_program', function (Blueprint $table) {
                $table->unsignedInteger('draht_id')->nullable();
            });
        }
        if (! Schema::hasTable('team')) {
            Schema::create('team', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->unsignedInteger('event');
                $table->unsignedInteger('first_program')->nullable();
                $table->string('name');
                $table->unsignedInteger('team_number_hot')->nullable();
                $table->string('organization')->nullable();
            });
        }
        if (! Schema::hasTable('event_volunteer_meal_option')) {
            Schema::create('event_volunteer_meal_option', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->string('value', 64);
                $table->string('label', 120);
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('event_team_field')) {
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
        }
        if (! Schema::hasTable('event_team_field_value')) {
            Schema::create('event_team_field_value', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('team');
                $table->unsignedInteger('event_team_field');
                $table->text('value');
                $table->timestamp('updated_at')->nullable();
            });
        }
        if (! Schema::hasTable('event_team_meal_count')) {
            Schema::create('event_team_meal_count', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('team');
                $table->string('meal_value', 64);
                $table->unsignedInteger('count')->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }
        if (! Schema::hasTable('event_team_photo_count')) {
            Schema::create('event_team_photo_count', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('team');
                $table->string('bucket', 16);
                $table->unsignedInteger('count')->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    /**
     * @return array{Authorization: string}
     */
    private function ssoBearer(string $email): array
    {
        $payload = [
            'iss' => 'https://sso.hands-on-technology.org/realms/master',
            'aud' => 'node',
            'sub' => 'coach-sso',
            'email' => $email,
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        return ['Authorization' => 'Bearer '.JWT::encode($payload, $this->privatePem, 'RS256')];
    }

    private function installKeycloakKey(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($key);

        $privatePem = '';
        openssl_pkey_export($key, $privatePem);
        $this->privatePem = $privatePem;
        $details = openssl_pkey_get_details($key);
        $path = base_path($this->publicKeyRelativePath);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $details['key']);
        config(['services.keycloak.public_key_path' => $this->publicKeyRelativePath]);
    }
}
