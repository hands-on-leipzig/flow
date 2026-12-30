<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PublishController;
use App\Http\Controllers\Api\VolunteerPublicFormController;
use App\Mail\PublicOtpMail;
use App\Models\Event;
use App\Models\VolunteerPerson;
use App\Services\PublicFormOtpService;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VolunteerPublicFormTest extends TestCase
{
    private string $privatePem = '';

    private string $publicKeyRelativePath = 'storage/framework/testing/oauth-public.pem';

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Volunteer public form tests require sqlite.');
        }

        Carbon::setTestNow('2026-09-01');
        Cache::flush();
        $this->createSchema();
        $this->truncateData();
        $this->seedSeason();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_publish_volunteer_data_entry_get_and_post(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => false]);
        $controller = app(PublishController::class);

        $get = $controller->getPublicVolunteerDataEntry(1);
        $this->assertSame(200, $get->getStatusCode());
        $this->assertFalse($get->getData(true)['public_volunteer_data_entry']);

        $post = $controller->setPublicVolunteerDataEntry(1, Request::create('/', 'POST', [
            'public_volunteer_data_entry' => true,
        ]));
        $this->assertSame(200, $post->getStatusCode());
        $this->assertTrue($post->getData(true)['public_volunteer_data_entry']);
    }

    public function test_schedule_information_includes_volunteer_data_entry_when_enabled_and_level_below_four(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 1,
            'last_change' => now(),
        ]);

        $this->mock(\App\Http\Controllers\Api\DrahtController::class, function ($mock) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'address' => 'Test',
                'contact' => [],
                'programs' => [],
            ]));
        });

        $response = $this->getJson('/api/publish/public-information/1');

        $response->assertOk();
        $response->assertJsonPath('volunteer_data_entry.enabled', true);
    }

    public function test_public_level_query_does_not_override_the_published_level(): void
    {
        $this->seedEvent();
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 1,
            'last_change' => now(),
        ]);

        $this->mock(\App\Http\Controllers\Api\DrahtController::class, function ($mock) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'address' => 'Test',
                'contact' => [],
                'programs' => [],
            ]));
        });

        $this->getJson('/api/publish/public-information/1?level=4')
            ->assertOk()
            ->assertJsonPath('level', 1);

        $this->assertSame(1, (int) DB::table('publication')->where('event', 1)->value('level'));
    }

    public function test_planner_preview_level_overrides_only_the_payload(): void
    {
        $this->seedEvent();
        $this->installKeycloakKey();
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 1,
            'last_change' => now(),
        ]);

        $this->mock(\App\Http\Controllers\Api\DrahtController::class, function ($mock) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'address' => 'Test',
                'contact' => [],
                'programs' => [],
            ]));
        });

        $payload = [
            'iss' => 'https://sso.hands-on-technology.org/realms/master',
            'aud' => 'flow',
            'sub' => 'planner-preview',
            'email' => 'planner@example.com',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $this->withHeaders([
            'Authorization' => 'Bearer '.JWT::encode($payload, $this->privatePem, 'RS256'),
        ])->getJson('/api/publish/public-information/1?level=4')
            ->assertOk()
            ->assertJsonPath('level', 4);

        $this->assertSame(1, (int) DB::table('publication')->where('event', 1)->value('level'));
    }

    public function test_preview_level_is_stored_apart_from_the_published_level(): void
    {
        $this->seedEvent();
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 1,
            'last_change' => now(),
        ]);

        $controller = app(PublishController::class);
        $saved = $controller->setPublicationPreviewLevel(1, Request::create('/', 'POST', ['level' => 3]));
        $this->assertSame(200, $saved->getStatusCode());
        $this->assertSame(3, (int) DB::table('event')->where('id', 1)->value('publication_preview_level'));
        $this->assertSame(1, (int) DB::table('publication')->where('event', 1)->value('level'));
        $this->assertSame(1, DB::table('publication')->where('event', 1)->count());

        $loaded = $controller->getPublicationLevel(1);
        $this->assertSame(1, $loaded->getData(true)['level']);
        $this->assertSame(3, $loaded->getData(true)['preview_level']);

        $this->mock(\App\Services\CalendarFeedService::class, function ($mock) {
            $mock->shouldReceive('tryRebuildOne')->once()->andReturn('skipped');
        });

        $applied = $controller->setPublicationLevel(1, Request::create('/', 'POST', ['level' => 3]));
        $this->assertSame(200, $applied->getStatusCode());
        $this->assertNull(DB::table('event')->where('id', 1)->value('publication_preview_level'));
        $this->assertSame(3, (int) DB::table('publication')->orderByDesc('id')->value('level'));
    }

    public function test_schedule_information_includes_volunteer_data_entry_when_enabled_at_level_four(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 4,
            'last_change' => now(),
        ]);

        $this->mock(\App\Http\Controllers\Api\DrahtController::class, function ($mock) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'address' => 'Test',
                'contact' => [],
                'programs' => [],
            ]));
        });

        $response = $this->getJson('/api/publish/public-information/1');

        $response->assertOk();
        $response->assertJsonPath('volunteer_data_entry.enabled', true);
    }

    public function test_schedule_information_omits_volunteer_data_entry_when_disabled(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => false]);
        DB::table('publication')->insert([
            'event' => 1,
            'level' => 1,
            'last_change' => now(),
        ]);

        $this->mock(\App\Http\Controllers\Api\DrahtController::class, function ($mock) {
            $mock->shouldReceive('show')->andReturn(response()->json([
                'address' => 'Test',
                'contact' => [],
                'programs' => [],
            ]));
        });

        $response = $this->getJson('/api/publish/public-information/1');

        $response->assertOk();
        $this->assertArrayNotHasKey('volunteer_data_entry', $response->json());
    }

    public function test_lookup_returns_404_when_email_not_on_roster(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $controller = app(VolunteerPublicFormController::class);

        try {
            $controller->lookup(
                $this->formRequest('/api/public-volunteer-form/test-event/lookup', 'GET', ['email' => 'nobody@example.com']),
                'test-event'
            );
            $this->fail('Expected not found exception.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_lookup_returns_roster_payload_for_member(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        DB::table('volunteer_person')->insert([
            'id' => 10,
            'regional_partner' => 1,
            'first_name' => 'Max',
            'last_name' => 'Muster',
            'email' => 'max@example.com',
            'mobile' => '+491234',
            'organization' => null,
            'updated_at' => now(),
        ]);
        DB::table('event_volunteer_roster')->insert([
            'id' => 100,
            'event' => 1,
            'volunteer_person' => 10,
            'created_at' => now(),
        ]);
        DB::table('event_volunteer_roster_detail')->insert([
            'event_volunteer_roster' => 100,
            't_shirt_cut' => 'maenner',
            't_shirt_size' => 'L',
            'meal' => 'standard',
            'photo_consent' => null,
            'updated_at' => now(),
        ]);

        $controller = app(VolunteerPublicFormController::class);
        $response = $controller->lookup(
            $this->formRequest('/api/public-volunteer-form/test-event/lookup', 'GET', ['email' => 'max@example.com']),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('Max', $payload['form']['person']['first_name']);
        $this->assertSame('standard', $payload['form']['detail']['meal']);
        $this->assertNull($payload['form']['detail']['photo_consent']);
        $this->assertArrayNotHasKey('notes', $payload['form']['detail']);
        $this->assertArrayHasKey('organization', $payload['form']['person']);
        $this->assertNotEmpty($payload['form']['meal_options']);
        $this->assertNotEmpty($payload['form']['fields']);
        $this->assertCount(1, $payload['people']);
        $this->assertSame(10, $payload['people'][0]['id']);
    }

    public function test_lookup_custom_only_includes_public_form_fields(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        DB::table('event_volunteer_field')->insert([
            [
                'id' => 1,
                'event' => 1,
                'field_key' => 'on_form',
                'label' => 'On Form',
                'type' => 'text',
                'options' => null,
                'sequence' => 1,
                'public_form' => true,
            ],
            [
                'id' => 2,
                'event' => 1,
                'field_key' => 'internal_only',
                'label' => 'Internal',
                'type' => 'text',
                'options' => null,
                'sequence' => 2,
                'public_form' => false,
            ],
        ]);
        DB::table('event_volunteer_field_value')->insert([
            [
                'event_volunteer_roster' => 100,
                'event_volunteer_field' => 1,
                'value' => 'visible',
                'updated_at' => now(),
            ],
            [
                'event_volunteer_roster' => 100,
                'event_volunteer_field' => 2,
                'value' => 'hidden',
                'updated_at' => now(),
            ],
        ]);

        $controller = app(VolunteerPublicFormController::class);
        $response = $controller->lookup(
            $this->formRequest('/api/public-volunteer-form/test-event/lookup', 'GET', ['email' => 'max@example.com']),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('visible', $payload['form']['custom']['on_form']);
        $this->assertArrayNotHasKey('internal_only', $payload['form']['custom']);
        $fieldKeys = collect($payload['form']['fields'])->pluck('field_key')->filter()->all();
        $this->assertContains('on_form', $fieldKeys);
        $this->assertNotContains('internal_only', $fieldKeys);
    }

    public function test_form_shows_the_question_or_else_the_label(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $base = ['event' => 1, 'type' => 'text', 'options' => null, 'public_form' => true];
        DB::table('event_volunteer_field')->insert([
            $base + ['field_key' => 'eve', 'label' => 'Vorabend', 'question' => 'Kommst du am Vorabend?', 'sequence' => 1],
            $base + ['field_key' => 'note', 'label' => 'Anmerkung', 'question' => null, 'sequence' => 2],
        ]);

        $response = app(VolunteerPublicFormController::class)->lookup(
            $this->formRequest('/api/public-volunteer-form/test-event/lookup', 'GET', ['email' => 'max@example.com']),
            'test-event'
        );

        $labels = collect($response->getData(true)['form']['fields'])->pluck('label', 'key');
        $this->assertSame('Kommst du am Vorabend?', $labels['custom:eve']);
        $this->assertSame('Anmerkung', $labels['custom:note']);
        $this->assertSame('Essen', $labels['meal']);
    }

    public function test_lookup_returns_people_without_form_when_email_matches_two_roster_members(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->seedAdditionalRosterMember(11, 101, 'Eva', 'Beispiel');

        $controller = app(VolunteerPublicFormController::class);
        $response = $controller->lookup(
            $this->formRequest('/api/public-volunteer-form/test-event/lookup', 'GET', ['email' => 'max@example.com']),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertArrayNotHasKey('form', $payload);
        $this->assertCount(2, $payload['people']);
        $this->assertSame(11, $payload['people'][0]['id']);
        $this->assertSame('Eva', $payload['people'][0]['first_name']);
        $this->assertSame(10, $payload['people'][1]['id']);
        $this->assertSame('Max', $payload['people'][1]['first_name']);
    }

    public function test_person_returns_form_for_chosen_roster_member(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->seedAdditionalRosterMember(11, 101, 'Eva', 'Beispiel');

        $controller = app(VolunteerPublicFormController::class);
        $response = $controller->person(
            $this->formRequest('/api/public-volunteer-form/test-event/person/11', 'GET', ['email' => 'max@example.com']),
            'test-event',
            VolunteerPerson::query()->findOrFail(11)
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame(11, $payload['form']['person']['id']);
        $this->assertSame('Eva', $payload['form']['person']['first_name']);
    }

    public function test_save_writes_the_chosen_person_when_email_is_shared(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->seedAdditionalRosterMember(11, 101, 'Eva', 'Beispiel');
        $controller = app(VolunteerPublicFormController::class);

        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 11,
                    'first_name' => 'Eva-Maria',
                    'last_name' => 'Beispiel',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    't_shirt_cut' => 'frauen',
                    't_shirt_size' => 'S',
                    'meal' => 'vegetarisch',
                ],
                'custom' => [],
            ]),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Eva-Maria', $response->getData(true)['person']['first_name']);
        $this->assertSame('Eva-Maria', DB::table('volunteer_person')->where('id', 11)->value('first_name'));
        $this->assertSame('Max', DB::table('volunteer_person')->where('id', 10)->value('first_name'));
        $this->assertSame(
            'vegetarisch',
            DB::table('event_volunteer_roster_detail')->where('event_volunteer_roster', 101)->value('meal')
        );
        $this->assertSame(
            'standard',
            DB::table('event_volunteer_roster_detail')->where('event_volunteer_roster', 100)->value('meal')
        );
    }

    public function test_save_returns_422_when_person_id_is_missing(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $controller = app(VolunteerPublicFormController::class);

        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [],
                'custom' => [],
            ]),
            'test-event'
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Person ist erforderlich.', $response->getData(true)['error']);
    }

    public function test_save_persists_person_detail_and_custom(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember(['photo_consent' => null]);
        DB::table('event_volunteer_field')->insert([
            'id' => 1,
            'event' => 1,
            'field_key' => 'vegan',
            'label' => 'Vegan',
            'type' => 'boolean',
            'options' => null,
            'sequence' => 1,
            'public_form' => true,
        ]);

        $controller = app(VolunteerPublicFormController::class);
        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Maximilian',
                    'last_name' => 'Muster',
                    'mobile' => '+491234567890',
                    'organization' => 'Robo Club',
                ],
                'detail' => [
                    't_shirt_cut' => 'maenner',
                    't_shirt_size' => 'M',
                    'meal' => 'vegetarisch',
                ],
                'custom' => [
                    'vegan' => true,
                ],
            ]),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $this->assertSame('Maximilian', $payload['person']['first_name']);
        $this->assertSame('Robo Club', $payload['person']['organization']);
        $this->assertSame('vegetarisch', $payload['detail']['meal']);
        $this->assertArrayNotHasKey('notes', $payload['detail']);
        $this->assertTrue($payload['custom']['vegan']);

        $this->assertSame('Maximilian', DB::table('volunteer_person')->where('id', 10)->value('first_name'));
        $this->assertSame('Robo Club', DB::table('volunteer_person')->where('id', 10)->value('organization'));
        $this->assertSame('vegetarisch', DB::table('event_volunteer_roster_detail')->where('event_volunteer_roster', 100)->value('meal'));
        $this->assertSame('1', DB::table('event_volunteer_field_value')->where('event_volunteer_roster', 100)->value('value'));
    }

    public function test_save_returns_404_when_email_not_on_roster(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $controller = app(VolunteerPublicFormController::class);

        try {
            $controller->save(
                $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                    'email' => 'nobody@example.com',
                    'person' => [
                        'id' => 10,
                        'first_name' => 'A',
                        'last_name' => 'B',
                        'mobile' => null,
                    ],
                    'detail' => [],
                    'custom' => [],
                ]),
                'test-event'
            );
            $this->fail('Expected not found exception.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_save_returns_404_when_feature_disabled(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => false]);
        $this->seedRosterMember();
        $controller = app(VolunteerPublicFormController::class);

        try {
            $controller->save(
                $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                    'email' => 'max@example.com',
                    'person' => [
                        'id' => 10,
                        'first_name' => 'Max',
                        'last_name' => 'Muster',
                        'mobile' => null,
                    ],
                    'detail' => [],
                    'custom' => [],
                ]),
                'test-event'
            );
            $this->fail('Expected not found exception.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_save_does_not_update_photo_consent_from_request(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember(['photo_consent' => null]);
        $controller = app(VolunteerPublicFormController::class);

        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    't_shirt_cut' => 'maenner',
                    't_shirt_size' => 'L',
                    'meal' => 'standard',
                    'photo_consent' => true,
                ],
                'custom' => [],
            ]),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->getData(true)['detail']['photo_consent']);
        $this->assertNull(
            DB::table('event_volunteer_roster_detail')->where('event_volunteer_roster', 100)->value('photo_consent')
        );
    }

    public function test_save_returns_422_for_invalid_meal(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $controller = app(VolunteerPublicFormController::class);

        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    't_shirt_cut' => 'maenner',
                    't_shirt_size' => 'L',
                    'meal' => 'invalid-meal',
                ],
                'custom' => [],
            ]),
            'test-event'
        );

        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_save_returns_422_for_unknown_custom_field(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $controller = app(VolunteerPublicFormController::class);

        $response = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    't_shirt_cut' => 'maenner',
                    't_shirt_size' => 'L',
                    'meal' => 'standard',
                ],
                'custom' => [
                    'unknown_field' => 'x',
                ],
            ]),
            'test-event'
        );

        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_save_returns_422_when_collect_flags_off(): void
    {
        $this->seedEvent([
            'public_volunteer_data_entry' => true,
            'volunteer_collect_t_shirt' => false,
            'collect_meal' => false,
        ]);
        $this->seedRosterMember([
            't_shirt_cut' => null,
            't_shirt_size' => null,
            'meal' => null,
        ]);
        $controller = app(VolunteerPublicFormController::class);

        $shirtRejected = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    't_shirt_cut' => 'maenner',
                    't_shirt_size' => 'L',
                ],
                'custom' => [],
            ]),
            'test-event'
        );
        $this->assertSame(422, $shirtRejected->getStatusCode());
        $this->assertSame(
            'T-Shirt-Angaben sind für diese Veranstaltung deaktiviert.',
            $shirtRejected->getData(true)['error']
        );

        $mealRejected = $controller->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => [
                    'id' => 10,
                    'first_name' => 'Max',
                    'last_name' => 'Muster',
                    'mobile' => '+491701234567',
                ],
                'detail' => [
                    'meal' => 'standard',
                ],
                'custom' => [],
            ]),
            'test-event'
        );
        $this->assertSame(422, $mealRejected->getStatusCode());
        $this->assertSame(
            'Essenswahl ist für diese Veranstaltung deaktiviert.',
            $mealRejected->getData(true)['error']
        );
    }

    public function test_save_works_without_shirt_and_meal_when_collect_flags_off(): void
    {
        $this->seedEvent([
            'public_volunteer_data_entry' => true,
            'volunteer_collect_t_shirt' => false,
            'collect_meal' => false,
        ]);
        $this->seedRosterMember(['t_shirt_cut' => null, 't_shirt_size' => null, 'meal' => null]);

        $response = app(VolunteerPublicFormController::class)->save(
            $this->formRequest('/api/public-volunteer-form/test-event/save', 'POST', [
                'email' => 'max@example.com',
                'person' => ['id' => 10, 'first_name' => 'Maxi', 'last_name' => 'Muster', 'mobile' => '+491701234567'],
                'detail' => [],
                'custom' => [],
            ]),
            'test-event'
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Maxi', DB::table('volunteer_person')->where('id', 10)->value('first_name'));
    }

    public function test_otp_mail_is_not_sent_without_tester_on_non_prod(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        Mail::fake();

        $this->postJson('/api/public-volunteer-form/test-event/otp', [
            'email' => 'nobody@example.com',
        ])->assertOk()->assertJsonPath('ok', true);
        Mail::assertNothingSent();

        $this->postJson('/api/public-volunteer-form/test-event/otp', [
            'email' => 'max@example.com',
        ])->assertOk();
        Mail::assertNothingSent();
    }

    public function test_otp_mail_goes_to_tester_on_non_prod(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->installKeycloakKey();
        Mail::fake();

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-volunteer-form/test-event/otp', [
                'email' => 'nobody@example.com',
            ])
            ->assertOk();
        Mail::assertNothingSent();

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-volunteer-form/test-event/otp', [
                'email' => 'max@example.com',
            ])
            ->assertOk();
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('tester@example.com')
                && $mail->intendedEmail === 'max@example.com'
                && $mail->eventName === 'Event Test Event'
                && preg_match('/^\d{6}$/', $mail->code) === 1;
        });
        Mail::assertNotSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('max@example.com');
        });
    }

    public function test_otp_verify_unlocks_lookup(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->installKeycloakKey();
        Mail::fake();

        $this->getJson('/api/public-volunteer-form/test-event/lookup?email=max@example.com')
            ->assertStatus(401);

        $this->withHeaders($this->ssoBearer('tester@example.com'))
            ->postJson('/api/public-volunteer-form/test-event/otp', [
                'email' => 'max@example.com',
            ])
            ->assertOk();

        $code = null;
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) use (&$code) {
            $code = $mail->code;

            return $mail->hasTo('tester@example.com');
        });

        $token = $this->postJson('/api/public-volunteer-form/test-event/otp/verify', [
            'email' => 'max@example.com',
            'code' => $code,
        ])->assertOk()->json('token');

        $this->assertIsString($token);
        $this->withHeader(PublicFormOtpService::TOKEN_HEADER, $token)
            ->getJson('/api/public-volunteer-form/test-event/lookup?email=max@example.com')
            ->assertOk()
            ->assertJsonPath('form.person.first_name', 'Max');
    }

    public function test_otp_mail_goes_to_roster_member_on_production(): void
    {
        config(['app.env' => 'production']);
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        Mail::fake();

        $this->postJson('/api/public-volunteer-form/test-event/otp', [
            'email' => 'max@example.com',
        ])->assertOk();
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('max@example.com')
                && $mail->intendedEmail === null
                && $mail->eventName === 'Event Test Event';
        });
    }

    public function test_otp_is_sent_when_one_of_several_people_with_the_same_email_is_on_the_roster(): void
    {
        config(['app.env' => 'production']);
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        DB::table('volunteer_person')->insert([
            'id' => 11,
            'regional_partner' => 1,
            'first_name' => 'Eva',
            'last_name' => 'Beispiel',
            'email' => 'max@example.com',
            'mobile' => null,
            'organization' => null,
            'updated_at' => now(),
        ]);
        Mail::fake();

        $this->postJson('/api/public-volunteer-form/test-event/otp', [
            'email' => 'max@example.com',
        ])->assertOk();
        Mail::assertSent(PublicOtpMail::class, function (PublicOtpMail $mail) {
            return $mail->hasTo('max@example.com');
        });
    }

    public function test_keycloak_token_unlocks_lookup_without_otp(): void
    {
        $this->seedEvent(['public_volunteer_data_entry' => true]);
        $this->seedRosterMember();
        $this->installKeycloakKey();

        $this->withHeaders($this->ssoBearer('max@example.com'))
            ->getJson('/api/public-volunteer-form/test-event/lookup?email=max@example.com')
            ->assertOk()
            ->assertJsonPath('form.person.first_name', 'Max');

        $this->withHeaders($this->ssoBearer('max@example.com'))
            ->getJson('/api/public-volunteer-form/test-event/lookup?email=other@example.com')
            ->assertStatus(401);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function formRequest(string $uri, string $method, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $email = strtolower(trim((string) ($params['email'] ?? '')));
        $event = Event::query()->find(1);
        if ($email !== '' && $event) {
            $request->headers->set(
                PublicFormOtpService::TOKEN_HEADER,
                app(PublicFormOtpService::class)->issueVerifiedSession(
                    PublicFormOtpService::PURPOSE_VOLUNTEER,
                    (int) $event->id,
                    $email,
                ),
            );
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $detailOverrides
     */
    private function seedRosterMember(array $detailOverrides = []): void
    {
        DB::table('volunteer_person')->insert([
            'id' => 10,
            'regional_partner' => 1,
            'first_name' => 'Max',
            'last_name' => 'Muster',
            'email' => 'max@example.com',
            'mobile' => '+491234',
            'organization' => null,
            'updated_at' => now(),
        ]);
        DB::table('event_volunteer_roster')->insert([
            'id' => 100,
            'event' => 1,
            'volunteer_person' => 10,
            'created_at' => now(),
        ]);
        DB::table('event_volunteer_meal_option')->insert([
            ['event' => 1, 'value' => 'standard', 'label' => 'Standard', 'sequence' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['event' => 1, 'value' => 'vegetarisch', 'label' => 'Vegetarisch', 'sequence' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('event_volunteer_roster_detail')->insert(array_merge([
            'event_volunteer_roster' => 100,
            't_shirt_cut' => 'maenner',
            't_shirt_size' => 'L',
            'meal' => 'standard',
            'photo_consent' => null,
            'updated_at' => now(),
        ], $detailOverrides));
    }

    private function seedAdditionalRosterMember(int $personId, int $rosterId, string $firstName, string $lastName): void
    {
        DB::table('volunteer_person')->insert([
            'id' => $personId,
            'regional_partner' => 1,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => 'max@example.com',
            'mobile' => null,
            'organization' => null,
            'updated_at' => now(),
        ]);
        DB::table('event_volunteer_roster')->insert([
            'id' => $rosterId,
            'event' => 1,
            'volunteer_person' => $personId,
            'created_at' => now(),
        ]);
        DB::table('event_volunteer_roster_detail')->insert([
            'event_volunteer_roster' => $rosterId,
            't_shirt_cut' => 'frauen',
            't_shirt_size' => 'S',
            'meal' => 'standard',
            'photo_consent' => null,
            'updated_at' => now(),
        ]);
    }

    private function truncateData(): void
    {
        DB::table('event_volunteer_field_value')->delete();
        DB::table('event_volunteer_field')->delete();
        DB::table('event_volunteer_roster_detail')->delete();
        DB::table('event_volunteer_roster')->delete();
        DB::table('event_volunteer_meal_option')->delete();
        DB::table('volunteer_person')->delete();
        DB::table('publication')->delete();
        DB::table('event_program')->delete();
        DB::table('event')->delete();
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedEvent(array $overrides = []): void
    {
        DB::table('event')->insert(array_merge([
            'id' => 1,
            'name' => 'Test Event',
            'slug' => 'test-event',
            'regional_partner' => 1,
            'level' => 1,
            'season' => 1,
            'date' => '2026-09-01',
            'days' => 1,
            'link' => 'https://example.com/test-event',
            'public_helper_search' => false,
            'public_volunteer_data_entry' => false,
        ], $overrides));
    }

    private function createSchema(): void
    {
        if (! Schema::hasTable('m_season')) {
            Schema::create('m_season', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->unsignedSmallInteger('year');
            });
        }

        if (! Schema::hasTable('m_first_program')) {
            Schema::create('m_first_program', function (Blueprint $table) {
                $table->unsignedInteger('id')->primary();
                $table->string('name')->nullable();
                $table->string('display_name')->nullable();
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->string('color_hex', 6)->nullable();
            });
        }

        if (! Schema::hasTable('event_program')) {
            Schema::create('event_program', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('first_program')->nullable();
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
                $table->string('link')->nullable();
                $table->boolean('public_helper_search')->default(false);
                $table->boolean('public_volunteer_data_entry')->default(false);
                $table->boolean('volunteer_collect_t_shirt')->default(true);
                $table->boolean('collect_meal')->default(true);
                $table->unsignedTinyInteger('publication_preview_level')->nullable();
            });
        }

        if (Schema::hasTable('event') && ! Schema::hasColumn('event', 'publication_preview_level')) {
            Schema::table('event', function (Blueprint $table) {
                $table->unsignedTinyInteger('publication_preview_level')->nullable();
            });
        }

        if (! Schema::hasTable('plan')) {
            Schema::create('plan', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->timestamp('last_change')->nullable();
            });
        }

        if (! Schema::hasTable('publication')) {
            Schema::create('publication', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedTinyInteger('level');
                $table->timestamp('last_change')->nullable();
                $table->boolean('volunteer_public')->default(false);
            });
        }

        if (! Schema::hasTable('volunteer_person')) {
            Schema::create('volunteer_person', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('regional_partner');
                $table->string('first_name');
                $table->string('last_name');
                $table->string('email')->nullable();
                $table->string('mobile')->nullable();
                $table->string('organization')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('event_volunteer_roster')) {
            Schema::create('event_volunteer_roster', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->unsignedInteger('volunteer_person');
                $table->timestamp('created_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
            });
        }

        if (! Schema::hasTable('event_volunteer_roster_detail')) {
            Schema::create('event_volunteer_roster_detail', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_volunteer_roster');
                $table->string('t_shirt_cut', 20)->nullable();
                $table->string('t_shirt_size', 10)->nullable();
                $table->string('meal', 30)->nullable();
                $table->boolean('photo_consent')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique('event_volunteer_roster');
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

        if (! Schema::hasTable('event_volunteer_field')) {
            Schema::create('event_volunteer_field', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event');
                $table->string('field_key', 64);
                $table->string('label', 120);
                $table->string('question')->nullable();
                $table->string('type', 20);
                $table->json('options')->nullable();
                $table->unsignedSmallInteger('sequence')->default(0);
                $table->boolean('public_form')->default(false);
            });
        }

        if (! Schema::hasTable('event_volunteer_field_value')) {
            Schema::create('event_volunteer_field_value', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('event_volunteer_roster');
                $table->unsignedInteger('event_volunteer_field');
                $table->text('value')->nullable();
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
            'aud' => 'hero',
            'sub' => 'volunteer-sso',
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
