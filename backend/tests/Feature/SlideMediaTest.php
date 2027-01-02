<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** Photos, live QR codes and logos that organisers put on slides. */
class SlideMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->createSchema();
        Storage::fake('public');
        DB::table('event')->insert([
            ['id' => 1, 'qrcode' => $this->png(100), 'wifi_qrcode' => null, 'regional_partner' => 5],
            ['id' => 2, 'qrcode' => null, 'wifi_qrcode' => null, 'regional_partner' => 6],
        ]);
        DB::table('regional_partner')->insert([['id' => 5], ['id' => 6]]);
        DB::table('slideshow')->insert(['id' => 10, 'event' => 1]);

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn(false);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => $id === 1);
        $user->shouldReceive('hasRegionalPartnerAccess')->andReturnUsing(fn (int $id) => $id === 5);
        $this->actingAs($user);
    }

    public function test_a_photo_is_stored_listed_with_its_slides_and_deleted_with_its_file(): void
    {
        $photo = $this->postJson('/api/events/1/media', ['file' => UploadedFile::fake()->image('Aula Nord.jpg', 40, 30)])
            ->assertCreated()
            ->assertJsonPath('title', 'Aula Nord')
            ->assertJsonPath('slides', []);
        $path = str_replace('/storage/', '', $photo->json('url'));
        Storage::disk('public')->assertExists($path);

        // Stored as the editor does it: JSON inside JSON, slashes escaped.
        $this->addSlide([['type' => 'Image', 'src' => $photo->json('url')]], 'Begrüßung');
        $this->addSlide([], 'Ohne Foto');
        $this->getJson('/api/events/1/media')->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slides', ['Begrüßung']);

        $this->deleteJson('/api/events/1/media/'.$photo->json('id'))->assertOk()->assertExactJson([]);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_photos_need_access_and_the_right_kind_of_file(): void
    {
        $file = fn () => ['file' => UploadedFile::fake()->image('a.jpg')];
        $this->postJson('/api/events/2/media', $file())->assertForbidden();
        $this->getJson('/api/events/2/media')->assertForbidden();
        $this->postJson('/api/events/1/media', ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertUnprocessable();
        $this->postJson('/api/events/1/media', ['file' => UploadedFile::fake()->image('a.jpg')->size(3000)])->assertUnprocessable();

        // The photo of another event is out of reach.
        DB::table('event_media')->insert(['id' => 9, 'event' => 2, 'title' => 'Fremd', 'path' => 'media/2/x.jpg']);
        $this->deleteJson('/api/events/1/media/9')->assertNotFound();
        $this->assertSame(1, DB::table('event_media')->count());
    }

    public function test_marked_qr_codes_follow_the_event_and_keep_their_size(): void
    {
        $id = $this->addSlide([
            ['type' => 'Image', 'flowQr' => 'plan', 'src' => 'alt', 'width' => 200, 'height' => 200, 'scaleX' => 0.5, 'scaleY' => 0.5],
            ['type' => 'Group', 'objects' => [['type' => 'Image', 'flowQr' => 'wifi', 'src' => 'alt']]],
            ['type' => 'Image', 'src' => 'fest', 'leer' => (object) []],
        ]);

        $first = $this->elements("/api/slides/$id", 'content');
        $this->assertSame('data:image/png;base64,'.$this->png(100), $first->objects[0]->src);
        $this->assertEquals([100, 1.0], [$first->objects[0]->width, $first->objects[0]->scaleX]);
        // No WLAN: the last code stays. Everything else is untouched.
        $this->assertSame('alt', $first->objects[1]->objects[0]->src);
        $this->assertSame('fest', $first->objects[2]->src);
        $this->assertEquals((object) [], $first->objects[2]->leer);

        $version = $this->getJson('/api/carousel/1/screens/1/state')->json('version');
        DB::table('event')->where('id', 1)->update(['wifi_qrcode' => 'QUJD']);
        $this->assertNotSame($version, $this->getJson('/api/carousel/1/screens/1/state')->json('version'));

        foreach ([
            "/api/slides/$id" => 'content',
            '/api/slideshow/1' => '0.slides.0.content',
            '/api/carousel/1/slideshows' => '0.slides.0.content',
            '/api/carousel/1/screens/1' => 'slideshow.slides.0.content',
        ] as $url => $key) {
            $this->assertSame('data:image/png;base64,QUJD', $this->elements($url, $key)->objects[1]->objects[0]->src, $url);
        }
        $this->assertStringContainsString('alt', DB::table('slide')->value('content'));
    }

    public function test_photo_slides_show_all_photos_or_the_chosen_ones(): void
    {
        $photo = fn (string $name) => $this->postJson('/api/events/1/media', ['file' => UploadedFile::fake()->image($name)])->json('id');
        $all = $this->putJson('/api/slideshow/10/add', ['type' => 'PhotosSlideContent', 'content' => '{}'])->assertOk()
            ->assertJsonPath('slide.name', 'Fotos')->json('slide.id');
        $shown = fn (int $slide) => array_column(json_decode($this->getJson("/api/slides/$slide")->json('content'), true)['photos'], 'id');
        $version = fn () => $this->getJson('/api/carousel/1/screens/1/state')->json('version');
        $this->assertSame([], $shown($all));

        $before = $version();
        [$first, $second] = [$photo('a.jpg'), $photo('b.jpg')];
        DB::table('event_media')->insert(['id' => 99, 'event' => 2, 'title' => 'Fremd', 'path' => 'media/2/x.jpg']);
        $this->assertSame([$second, $first], $shown($all));
        $this->assertNotSame($before, $version());

        $chosen = DB::table('slide')->insertGetId(['slideshow_id' => 10, 'type' => 'PhotosSlideContent', 'name' => 'Auswahl', 'content' => json_encode(['photoIds' => [$first, 99]])]);
        $this->assertSame([$first], $shown($chosen));
        $this->getJson('/api/events/1/media')
            ->assertJsonPath('0.slides', ['Fotos'])
            ->assertJsonPath('1.slides', ['Fotos', 'Auswahl']);
    }

    public function test_the_partner_slide_shows_the_logos_of_the_event_in_their_order(): void
    {
        DB::table('logo')->insert([
            ['id' => 1, 'path' => 'logos/a.png', 'regional_partner' => 5],
            ['id' => 2, 'path' => 'logos/b.png', 'regional_partner' => 5],
            ['id' => 3, 'path' => 'logos/aus.png', 'regional_partner' => 5],
        ]);
        $slide = $this->putJson('/api/slideshow/10/add', ['type' => 'PartnersSlideContent', 'content' => '{}'])->assertOk()
            ->assertJsonPath('slide.name', 'Unsere Partner')->json('slide.id');
        $logos = fn () => json_decode($this->getJson("/api/slides/$slide")->json('content'))->logos;
        $version = fn () => $this->getJson('/api/carousel/1/screens/1/state')->json('version');
        $this->assertSame([], $logos());

        $before = $version();
        DB::table('event_logo')->insert([['event' => 1, 'logo' => 1, 'sort_order' => 2], ['event' => 1, 'logo' => 2, 'sort_order' => 1], ['event' => 2, 'logo' => 3, 'sort_order' => 0]]);
        $this->assertSame(['/storage/logos/b.png', '/storage/logos/a.png'], $logos());
        $this->assertNotSame($before, $version());

        $this->putJson("/api/slides/$slide", ['content' => '{"hiddenLogos":[2]}'])->assertOk();
        $this->assertSame(['/storage/logos/a.png'], $logos());
    }

    public function test_the_season_slide_knows_the_season_of_the_event(): void
    {
        $slide = $this->putJson('/api/slideshow/10/add', ['type' => 'SeasonSlideContent', 'content' => '{}'])->assertOk()
            ->assertJsonPath('slide.name', 'Die Saison')->json('slide.id');
        $season = fn () => json_decode($this->getJson("/api/slides/$slide")->json('content'))->season;
        $this->assertNull($season());

        DB::table('m_season')->insert(['id' => 3, 'name' => 'BIOGLOW', 'year' => 2026]);
        DB::table('event')->where('id', 1)->update(['season' => 3]);
        $this->assertSame('BIOGLOW', $season());
    }

    public function test_a_new_host_slide_starts_with_the_house_from_the_address(): void
    {
        DB::table('event_program')->insert([['event' => 1, 'first_program' => 3, 'draht_id' => 71], ['event' => 1, 'first_program' => 2, 'draht_id' => 72]]);
        $addresses = ['71' => '', '72' => "\r\n<b>TU Musterstadt</b> \r\nCampusplatz 1\r\n12345 Musterstadt"];
        Http::fake(function ($request) use (&$addresses) {
            preg_match('#/events/(\d+)/scheduledata$#', $request->url(), $id);

            return $addresses === null ? Http::response('', 500) : Http::response(['address' => $addresses[$id[1]]]);
        });
        $name = fn (string $content = '{"name":""}') => json_decode($this->putJson('/api/slideshow/10/add', ['type' => 'HostSlideContent', 'content' => $content])
            ->assertOk()->assertJsonPath('slide.name', 'Euer Gastgeber')->json('slide.content'))->name;

        $this->assertSame('TU Musterstadt', $name());
        $this->assertSame('Verein', $name('{"name":"Verein"}'));
        $addresses['72'] = "Die Ausstellung findet am 23.04.2027 statt.\nSchule";
        $this->assertSame('', $name());
        $addresses = null;
        $this->assertSame('', $name());
    }

    public function test_the_host_slide_shows_only_own_images_and_a_code_for_the_website(): void
    {
        DB::table('logo')->insert([['id' => 1, 'path' => 'logos/a.png', 'regional_partner' => 5], ['id' => 2, 'path' => 'logos/b.png', 'regional_partner' => 6]]);
        DB::table('event_media')->insert([['id' => 7, 'event' => 1, 'title' => 'Haus', 'path' => 'media/1/a.jpg'], ['id' => 8, 'event' => 2, 'title' => 'Fremd', 'path' => 'media/2/b.jpg']]);
        $live = function (array $content) {
            $id = DB::table('slide')->insertGetId(['slideshow_id' => 10, 'type' => 'HostSlideContent', 'name' => 'Gastgeber', 'content' => json_encode($content)]);

            return json_decode($this->getJson("/api/slides/$id")->json('content'))->live;
        };

        $own = $live(['logoId' => 1, 'photoId' => 7, 'website' => 'https://example.org/']);
        $this->assertSame(['/storage/logos/a.png', '/storage/media/1/a.jpg'], [$own->logo, $own->photo]);
        $this->assertStringStartsWith('data:image/png;base64,', $own->qrcode);
        $this->getJson('/api/events/1/media')->assertJsonPath('0.slides', ['Gastgeber']);

        $this->assertEquals((object) ['logo' => null, 'photo' => null, 'qrcode' => null], $live(['logoId' => 2, 'photoId' => 8, 'website' => 'javascript:alert(1)']));
        $this->assertEquals((object) ['logo' => null, 'photo' => null, 'qrcode' => null], $live(['name' => 'Verein']));
    }

    public function test_logos_can_only_be_changed_with_access_to_the_partner(): void
    {
        DB::table('logo')->insert([['id' => 1, 'path' => 'logos/a.png', 'regional_partner' => 5], ['id' => 2, 'path' => 'logos/b.png', 'regional_partner' => 6]]);

        $this->patchJson('/api/logos/1', ['title' => 'Neu'])->assertOk();
        $this->patchJson('/api/logos/2', ['title' => 'Neu'])->assertForbidden();

        $this->postJson('/api/logos/1/toggle-event', ['event_id' => 1])->assertOk();
        $this->postJson('/api/logos/1/toggle-event', ['event_id' => 2])->assertForbidden();
        $this->postJson('/api/logos/2/toggle-event', ['event_id' => 1])->assertForbidden();
        $this->assertSame(1, DB::table('event_logo')->count());

        $order = fn (int $event) => ['event_id' => $event, 'logo_orders' => [['logo_id' => 1, 'sort_order' => 3]]];
        $this->postJson('/api/logos/update-sort-order', $order(1))->assertOk();
        $this->postJson('/api/logos/update-sort-order', $order(2))->assertForbidden();

        $upload = fn (int $partner) => ['file' => UploadedFile::fake()->image('a.png'), 'regional_partner' => $partner];
        $this->postJson('/api/logos', $upload(5))->assertSuccessful();
        $this->postJson('/api/logos', $upload(6))->assertForbidden();
    }

    private function elements(string $url, string $key): object
    {
        return json_decode(json_decode($this->getJson($url)->assertOk()->json($key))->background);
    }

    private function addSlide(array $objects, string $name = 'Folie'): int
    {
        return DB::table('slide')->insertGetId([
            'slideshow_id' => 10,
            'type' => 'FabricSlideContent',
            'name' => $name,
            'content' => json_encode(['background' => json_encode(['objects' => $objects])]),
        ]);
    }

    private function png(int $size): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($size, $size));

        return base64_encode((string) ob_get_clean());
    }

    private function createSchema(): void
    {
        foreach (['event_media', 'event_logo', 'logo', 'event_screen', 'slide', 'slideshow', 'event_program', 'm_first_program', 'event', 'm_season', 'regional_partner'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('regional_partner', fn (Blueprint $table) => $table->unsignedInteger('id')->primary());
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->text('qrcode')->nullable();
            $table->text('wifi_qrcode')->nullable();
            $table->unsignedInteger('regional_partner');
            $table->unsignedInteger('season')->nullable();
        });
        Schema::create('m_season', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->integer('year');
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('draht_id')->nullable();
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->integer('sequence')->default(0);
        });
        Schema::create('slideshow', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->integer('transition_time')->nullable();
            $table->boolean('standard')->nullable();
        });
        Schema::create('slide', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('slideshow_id');
            $table->string('type');
            $table->string('name')->nullable();
            $table->text('content')->nullable();
            $table->integer('transition_time')->nullable();
            $table->integer('order')->default(0);
            $table->boolean('active')->default(true);
        });
        Schema::create('logo', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title')->nullable();
            $table->string('link')->nullable();
            $table->string('path');
            $table->unsignedInteger('regional_partner');
        });
        Schema::create('event_logo', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('logo');
            $table->integer('sort_order')->default(0);
        });
        (require database_path('migrations/2026_12_25_120000_create_event_screen_table.php'))->up();
        (require database_path('migrations/2026_12_30_120000_add_livestream_to_event_screen.php'))->up();
        (require database_path('migrations/2027_01_02_120000_add_order_and_frame_to_slideshow.php'))->up();
        (require database_path('migrations/2026_12_29_180000_create_event_media_table.php'))->up();
    }
}
