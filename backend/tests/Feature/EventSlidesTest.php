<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\PublishController;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\SignsKeycloakTokens;
use Tests\TestCase;

class EventSlidesTest extends TestCase
{
    use SignsKeycloakTokens;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->createSchema();
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'A', 'wifi_ssid' => 'Gäste', 'wifi_password' => Crypt::encryptString('geheim'), 'wifi_instruction' => " Code FLL eingeben \n", 'wifi_qrcode' => 'QUJD'],
            ['id' => 2, 'name' => 'B', 'wifi_ssid' => 'Offen', 'wifi_password' => null, 'wifi_instruction' => null, 'wifi_qrcode' => 'QUJD'],
            ['id' => 3, 'name' => 'C', 'wifi_ssid' => '', 'wifi_password' => null, 'wifi_instruction' => null, 'wifi_qrcode' => null],
        ]);
        DB::table('slideshow')->insert([['id' => 10, 'event' => 1], ['id' => 20, 'event' => 2], ['id' => 30, 'event' => 3]]);
    }

    public function test_wifi_with_password_and_hint(): void
    {
        $this->addSlide(10, 'QrWifiSlideContent');

        $this->getJson('/api/carousel/1/wifi')->assertOk()->assertExactJson(['wifi' => [
            'ssid' => 'Gäste',
            'password' => 'geheim',
            'instruction' => 'Code FLL eingeben',
            'qrcode' => 'data:image/png;base64,QUJD',
        ]]);
    }

    public function test_the_password_stays_private_without_a_wifi_slide(): void
    {
        $this->addSlide(10, 'QrPlanSlideContent');
        // The slide of another event does not count.
        $this->addSlide(20, 'QrWifiSlideContent');

        $this->getJson('/api/carousel/1/wifi')->assertOk()->assertExactJson(['wifi' => null]);
    }

    public function test_a_hidden_wifi_slide_keeps_the_password_private_except_for_organisers(): void
    {
        $this->addSlide(10, 'QrWifiSlideContent');
        DB::table('slide')->update(['active' => false]);
        $admin = $this->bearerFor('admin', ['flow_admin']);

        $this->getJson('/api/carousel/1/wifi')->assertOk()->assertExactJson(['wifi' => null]);
        $this->getJson('/api/carousel/1/wifi', $admin)->assertOk()->assertJsonPath('wifi.password', 'geheim');

        // Without any slide it stays private for everyone.
        DB::table('slide')->delete();
        $this->getJson('/api/carousel/1/wifi', $admin)->assertOk()->assertExactJson(['wifi' => null]);
    }

    public function test_open_wifi_has_no_password_and_no_hint(): void
    {
        $this->addSlide(20, 'QrWifiSlideContent');

        $this->getJson('/api/carousel/2/wifi')
            ->assertJsonPath('wifi.password', '')
            ->assertJsonPath('wifi.instruction', '');
    }

    public function test_event_without_wifi(): void
    {
        $this->addSlide(30, 'QrWifiSlideContent');

        $this->getJson('/api/carousel/3/wifi')->assertOk()->assertExactJson(['wifi' => null]);
        $this->getJson('/api/carousel/99/wifi')->assertNotFound();
    }

    public function test_the_programs_decide_about_the_standard_slides(): void
    {
        $this->actAsOrganiserOf(3);
        $start = ['WelcomeSlideContent', 'SeasonSlideContent', 'HostSlideContent', 'AboutHotSlideContent', 'QrWifiSlideContent', 'TeamNumbersSlideContent', 'PublicPlanUpcomingSlideContent', 'TeamsTableSlideContent', 'PhotosSlideContent', 'QrWifiSlideContent'];

        $this->assertSame([...$start, 'PartnersSlideContent', 'TeamsMapSlideContent'], $this->typesOfNewSlideshow());

        DB::table('event_program')->insert(['event' => 3, 'first_program' => FirstProgram::CHALLENGE->value]);
        $this->assertSame([...$start, 'RobotGameSlideContent', 'PartnersSlideContent', 'TeamsMapSlideContent'], $this->typesOfNewSlideshow());

        DB::table('event_program')->insert(['event' => 3, 'first_program' => FirstProgram::FUTURE_8->value]);
        $this->assertSame(
            [...$start, 'SurveyCoachesSlideContent', 'FutureGameSlideContent', 'RobotGameSlideContent', 'PartnersSlideContent', 'QrWifiSlideContent', 'TeamsMapSlideContent'],
            $this->typesOfNewSlideshow(),
        );
    }

    public function test_the_standard_slideshow_is_created_once_and_again_after_deleting(): void
    {
        $this->actAsOrganiserOf(3);

        $created = $this->postJson('/api/slideshow/3/standard')->assertOk()
            ->assertJsonPath('created', true)
            ->assertJsonPath('slideshow.name', 'Veranstaltungstag')
            ->assertJsonPath('slideshow.standard', true)
            ->assertJsonCount(12, 'slideshow.slides');
        $id = $created->json('slideshow.id');

        // Renamed and with fewer slides it is still the same one.
        $this->putJson("/api/slideshow/$id", ['name' => 'Foyer'])->assertOk();
        $this->deleteJson('/api/slides/'.$created->json('slideshow.slides.0.id'))->assertOk();
        $this->postJson('/api/slideshow/3/standard')->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('slideshow.id', $id)
            ->assertJsonPath('slideshow.name', 'Foyer')
            ->assertJsonCount(11, 'slideshow.slides');
        $this->getJson('/api/slideshow/3')->assertOk()->assertJsonPath('*.id', [$id, 30]);
        $this->putJson('/api/slideshow/30', ['show_qr_code' => true])->assertOk();

        $this->deleteJson("/api/slideshow/$id")->assertOk();
        $this->postJson('/api/slideshow/3/standard')->assertOk()->assertJsonPath('created', true);
    }

    public function test_the_last_slideshow_is_replaced_at_once(): void
    {
        $this->actAsOrganiserOf(3);

        $id = $this->deleteJson('/api/slideshow/30')->assertOk()
            ->assertJsonPath('created.name', 'Veranstaltungstag')->json('created.id');
        $id = $this->deleteJson("/api/slideshow/$id")->assertOk()->assertJsonPath('created.standard', true)->json('created.id');

        DB::table('event')->where('id', 3)->update(['date' => '2020-01-24']);
        $this->deleteJson("/api/slideshow/$id")->assertOk()->assertJsonPath('created', null);
        $this->assertSame(0, DB::table('slideshow')->where('event', 3)->count());
    }

    public function test_an_event_that_is_over_gets_no_standard_slideshow(): void
    {
        $this->actAsOrganiserOf(3);
        $create = function (string $date, int $days) {
            DB::table('slideshow')->where('standard', true)->delete();
            DB::table('event')->where('id', 3)->update(['date' => $date, 'days' => $days]);

            return $this->postJson('/api/slideshow/3/standard')->assertOk()->json('created');
        };
        $this->travelTo('2027-01-24 12:00:00');

        $this->assertFalse($create('2027-01-23', 1));
        $this->assertSame(0, DB::table('slideshow')->where('standard', true)->count());
        $this->assertTrue($create('2027-01-23', 2));
        $this->assertTrue($create('2027-01-24', 1));
        $this->assertTrue($create('1970-01-01', 1));

        // One that exists stays, also after the event.
        $this->travelTo('2027-03-01 12:00:00');
        DB::table('event')->where('id', 3)->update(['date' => '2027-01-24']);
        $this->assertNotNull($this->postJson('/api/slideshow/3/standard')->assertOk()->json('slideshow.id'));
    }

    public function test_the_standard_slideshow_needs_access_to_the_event(): void
    {
        $this->actAsOrganiserOf(3);

        $this->postJson('/api/slideshow/1/standard')->assertForbidden();
        $this->assertSame(0, DB::table('slideshow')->where('standard', true)->count());
    }

    private function actAsOrganiserOf(int $event): void
    {
        $publish = Mockery::mock(PublishController::class);
        $publish->shouldReceive('linkAndQRcode')->with($event)->andReturn(response()->json([]));
        $this->app->instance(PublishController::class, $publish);
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn(false);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => $id === $event);
        $this->actingAs($user);
    }

    /** @return list<string> */
    private function typesOfNewSlideshow(): array
    {
        $id = $this->postJson('/api/slideshow/3', ['planId' => 5, 'name' => 'Neu'])->assertOk()->json('slideshow.id');

        return DB::table('slide')->where('slideshow_id', $id)->orderBy('order')->pluck('type')->all();
    }

    private function addSlide(int $slideshow, string $type): void
    {
        DB::table('slide')->insert(['slideshow_id' => $slideshow, 'type' => $type]);
    }

    private function createSchema(): void
    {
        foreach (['event_screen', 'event_logo', 'logo', 'event_media', 'slide', 'slideshow', 'event_program', 'm_first_program', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->date('date')->nullable();
            $table->integer('days')->nullable();
            $table->string('wifi_ssid')->nullable();
            $table->text('wifi_password')->nullable();
            $table->text('wifi_instruction')->nullable();
            $table->text('wifi_qrcode')->nullable();
        });
        Schema::create('slideshow', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->string('name')->nullable();
            $table->integer('transition_time')->nullable();
            $table->boolean('standard')->nullable();
            $table->unique(['event', 'standard']);
        });
        Schema::create('slide', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('slideshow_id');
            $table->string('type');
            $table->string('name')->nullable();
            $table->text('content')->nullable();
            $table->integer('order')->default(0);
            $table->boolean('active')->default(true);
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
        });
        (require database_path('migrations/2026_12_29_180000_create_event_media_table.php'))->up();
        (require database_path('migrations/2026_12_25_120000_create_event_screen_table.php'))->up();
        (require database_path('migrations/2027_01_02_120000_add_order_and_frame_to_slideshow.php'))->up();
        Schema::create('logo', function (Blueprint $table) {
            $table->increments('id');
            $table->string('path');
        });
        Schema::create('event_logo', function (Blueprint $table) {
            $table->unsignedInteger('event');
            $table->unsignedInteger('logo');
            $table->integer('sort_order')->default(0);
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->integer('sequence')->default(0);
        });
    }
}
