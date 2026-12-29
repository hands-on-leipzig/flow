<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\CarouselController;
use App\Http\Controllers\Api\PublishController;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class EventSlidesTest extends TestCase
{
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

    public function test_a_new_slideshow_starts_with_the_welcome_slide(): void
    {
        $this->assertSame(
            ['WelcomeSlideContent', 'PublicPlanUpcomingSlideContent', 'QrPlanSlideContent', 'RobotGameSlideContent'],
            $this->typesOfNewSlideshow(),
        );
    }

    public function test_a_new_slideshow_with_future_8_ends_with_the_surveys(): void
    {
        DB::table('event_program')->insert(['event' => 3, 'first_program' => FirstProgram::FUTURE_8->value]);

        $this->assertSame(
            ['WelcomeSlideContent', 'PublicPlanUpcomingSlideContent', 'QrPlanSlideContent', 'RobotGameSlideContent', 'SurveyTeamsSlideContent', 'SurveyCoachesSlideContent'],
            $this->typesOfNewSlideshow(),
        );
    }

    /** @return list<string> */
    private function typesOfNewSlideshow(): array
    {
        $publish = Mockery::mock(PublishController::class);
        $publish->shouldReceive('linkAndQRcode')->once()->with(3)->andReturn(response()->json([]));
        $this->app->instance(PublishController::class, $publish);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasEventAccess')->with(3)->andReturn(true);
        Auth::shouldReceive('user')->andReturn($user);

        $response = $this->app->make(CarouselController::class)
            ->generateSlideshow(Request::create('/', 'POST', ['planId' => 5, 'name' => 'Neu']), Event::findOrFail(3));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $slideshow = $response->getData()->slideshow->id;

        return DB::table('slide')->where('slideshow_id', $slideshow)->orderBy('order')->pluck('type')->all();
    }

    private function addSlide(int $slideshow, string $type): void
    {
        DB::table('slide')->insert(['slideshow_id' => $slideshow, 'type' => $type]);
    }

    private function createSchema(): void
    {
        foreach (['slide', 'slideshow', 'event_program', 'm_first_program', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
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
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->integer('sequence')->default(0);
        });
    }
}
