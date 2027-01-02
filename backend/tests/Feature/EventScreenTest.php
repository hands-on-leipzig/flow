<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\SignsKeycloakTokens;
use Tests\TestCase;

class EventScreenTest extends TestCase
{
    use SignsKeycloakTokens;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->createSchema();
        DB::table('event')->insert([['id' => 1, 'name' => 'Eigenes'], ['id' => 2, 'name' => 'Fremdes']]);
        DB::table('slideshow')->insert([
            ['id' => 10, 'name' => 'Vormittag', 'event' => 1],
            ['id' => 11, 'name' => 'Finale', 'event' => 1],
            ['id' => 20, 'name' => 'Fremd', 'event' => 2],
        ]);
        DB::table('slide')->insert([
            ['name' => 'B', 'type' => 'X', 'content' => '{}', 'order' => 2, 'slideshow_id' => 11, 'active' => true],
            ['name' => 'A', 'type' => 'X', 'content' => '{}', 'order' => 1, 'slideshow_id' => 11, 'active' => true],
            ['name' => 'Aus', 'type' => 'X', 'content' => '{}', 'order' => 0, 'slideshow_id' => 11, 'active' => false],
        ]);

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn(false);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => $id === 1);
        $this->actingAs($user);
    }

    public function test_every_event_has_screen_one_showing_the_oldest_slideshow(): void
    {
        $this->getJson('/api/events/1/screens')
            ->assertOk()
            ->assertExactJson([
                'screens' => [['number' => 1, 'name' => 'Bildschirm 1', 'slideshow_id' => 10, 'livestream' => false]],
                'slideshows' => [['id' => 11, 'name' => 'Finale'], ['id' => 10, 'name' => 'Vormittag']],
            ]);
        $this->assertSame(10, $this->shownOn(1));
        $this->assertSame(0, DB::table('event_screen')->count());
    }

    public function test_a_screen_shows_the_standard_slideshow_unless_another_one_is_chosen(): void
    {
        DB::table('slideshow')->insert(['id' => 12, 'name' => 'Veranstaltungstag', 'event' => 1, 'standard' => true]);

        $this->assertSame(12, $this->shownOn(1));
        $this->getJson('/api/events/1/screens')->assertOk()
            ->assertJsonPath('screens.0.slideshow_id', 12)
            ->assertJsonPath('slideshows.*.id', [12, 11, 10]);

        $this->putJson('/api/events/1/screens/1', ['slideshow' => 10])->assertOk();
        $this->assertSame(10, $this->shownOn(1));
    }

    public function test_screens_switch_independently(): void
    {
        $this->postJson('/api/events/1/screens')
            ->assertOk()
            ->assertJsonPath('screens.1.number', 1)
            ->assertJsonPath('screens.0', ['number' => 2, 'name' => 'Bildschirm 2', 'slideshow_id' => 10, 'livestream' => false]);

        $this->putJson('/api/events/1/screens/2', ['slideshow' => 11])->assertOk();
        $this->assertSame([10, 11], [$this->shownOn(1), $this->shownOn(2)]);

        $this->putJson('/api/events/1/screens/1', ['slideshow' => 11])->assertOk();
        $this->putJson('/api/events/1/screens/2', ['slideshow' => 10])->assertOk();
        $this->assertSame([11, 10], [$this->shownOn(1), $this->shownOn(2)]);

        $this->getJson('/api/carousel/1/screens/1')
            ->assertOk()
            ->assertJsonPath('slideshow.name', 'Finale')
            ->assertJsonPath('slideshow.slides.*.name', ['A', 'B']);
    }

    public function test_renaming_keeps_the_choice(): void
    {
        $this->putJson('/api/events/1/screens/1', ['slideshow' => 11])->assertOk();
        $this->putJson('/api/events/1/screens/1', ['name' => 'Foyer'])
            ->assertOk()
            ->assertJsonPath('screens.0', ['number' => 1, 'name' => 'Foyer', 'slideshow_id' => 11, 'livestream' => false]);
        $this->putJson('/api/events/1/screens/1', ['name' => ''])->assertUnprocessable();
    }

    public function test_only_the_screen_for_the_livestream_is_marked(): void
    {
        $this->postJson('/api/events/1/screens')->assertOk();
        $marked = fn () => array_map(fn (int $number) => [
            $this->getJson("/api/carousel/1/screens/$number")->assertOk()->json('livestream'),
            $this->getJson("/api/carousel/1/screens/$number/state")->assertOk()->json('livestream'),
        ], [1, 2, 9]);
        $this->assertSame([[false, false], [false, false], [false, false]], $marked());

        $this->putJson('/api/events/1/screens/2', ['livestream' => true])->assertOk()
            ->assertJsonPath('screens.*.livestream', [true, false]);
        $this->assertSame([[false, false], [true, true], [false, false]], $marked());

        $this->putJson('/api/events/1/screens/2', ['slideshow' => 11])->assertOk()->assertJsonPath('screens.0.livestream', true);
        $this->putJson('/api/events/1/screens/2', ['livestream' => false])->assertOk()->assertJsonPath('screens.0.livestream', false);
        $this->putJson('/api/events/1/screens/1', ['livestream' => true])->assertOk()->assertJsonPath('screens.1.livestream', true);
        $this->putJson('/api/events/1/screens/1', ['livestream' => 'x'])->assertUnprocessable();
    }

    public function test_deleted_screen_or_slideshow_falls_back_to_the_oldest_slideshow(): void
    {
        $this->postJson('/api/events/1/screens')->assertOk();
        $this->putJson('/api/events/1/screens/1', ['slideshow' => 11])->assertOk();
        $this->putJson('/api/events/1/screens/2', ['slideshow' => 11])->assertOk();

        $this->deleteJson('/api/events/1/screens/2')->assertOk()->assertJsonCount(1, 'screens');
        $this->assertSame(10, $this->shownOn(2));

        $this->deleteJson('/api/slideshow/11')->assertOk()->assertJsonPath('created', null);
        $this->assertSame(10, $this->shownOn(1));
    }

    public function test_screen_one_can_be_deleted_and_comes_back_when_no_screen_is_left(): void
    {
        $this->postJson('/api/events/1/screens', ['name' => 'Foyer'])->assertOk()
            ->assertJsonPath('screens.*.name', ['Foyer', 'Bildschirm 1']);

        $this->deleteJson('/api/events/1/screens/1')->assertOk()->assertJsonPath('screens.*.number', [2]);
        $this->putJson('/api/events/1/screens/1', ['name' => 'x'])->assertNotFound();
        $this->assertSame(10, $this->shownOn(1));

        $this->deleteJson('/api/events/1/screens/2')->assertOk()
            ->assertJsonPath('screens', [['number' => 1, 'name' => 'Bildschirm 1', 'slideshow_id' => 10, 'livestream' => false]]);
    }

    public function test_screens_and_slideshows_keep_the_order_of_the_organiser(): void
    {
        foreach (['B', 'C'] as $name) {
            $this->postJson('/api/events/1/screens', ['name' => $name])->assertOk();
        }
        $this->putJson('/api/events/1/screens/order', ['numbers' => [1, 3, 2]])->assertOk()
            ->assertJsonPath('screens.*.number', [1, 3, 2]);
        $this->postJson('/api/events/1/screens')->assertOk()->assertJsonPath('screens.*.number', [4, 1, 3, 2]);

        DB::table('slideshow')->insert(['id' => 12, 'name' => 'Dritte', 'event' => 1]);
        $this->putJson('/api/slideshow/1/order', ['slideshow_ids' => [10, 12, 11, 20]])->assertOk();
        $this->getJson('/api/slideshow/1')->assertJsonPath('*.id', [10, 12, 11]);
        $this->getJson('/api/events/1/screens')->assertJsonPath('slideshows.*.id', [10, 12, 11])
            ->assertJsonPath('screens.0.slideshow_id', 10);
        $this->assertNull(DB::table('slideshow')->where('id', 20)->value('position'));
        $this->putJson('/api/slideshow/1/order', ['slideshow_ids' => [12, 11, 10]])->assertOk();
        $this->assertSame(10, $this->shownOn(1));
        $this->putJson('/api/slideshow/2/order', ['slideshow_ids' => [20]])->assertForbidden();
        $this->putJson('/api/events/2/screens/order', ['numbers' => [1]])->assertForbidden();
    }

    public function test_a_slide_is_copied_and_added_at_the_chosen_place(): void
    {
        $names = fn (int $show) => DB::table('slide')->where('slideshow_id', $show)->orderBy('order')->pluck('name')->all();
        $slide = DB::table('slide')->where('name', 'A')->value('id');
        DB::table('slide')->where('id', $slide)->update(['content' => '{"a":1}', 'transition_time' => 7]);

        $this->postJson("/api/slides/$slide/copy", ['slideshow_id' => 11, 'order' => 2])->assertOk()
            ->assertJsonPath('slide.order', 2)->assertJsonPath('slide.transition_time', 7)->assertJsonPath('slide.content', '{"a":1}');
        $this->assertSame(['Aus', 'A', 'A', 'B'], $names(11));
        $this->postJson("/api/slides/$slide/copy", ['slideshow_id' => 10, 'order' => 99])->assertOk();
        $this->assertSame(['A'], $names(10));

        $this->putJson('/api/slideshow/11/add', ['type' => 'UrlSlideContent', 'content' => '{}', 'order' => 0])->assertOk();
        $this->assertSame(['Externer Inhalt', 'Aus', 'A', 'A', 'B'], $names(11));

        $this->postJson("/api/slides/$slide/copy", ['slideshow_id' => 20, 'order' => 0])->assertNotFound();
    }

    public function test_event_without_slideshow_shows_nothing(): void
    {
        DB::table('slideshow')->delete();

        $this->assertNull($this->shownOn(1));
        $this->getJson('/api/carousel/1/screens/1')->assertOk()->assertExactJson(['slideshow' => null, 'livestream' => false]);
    }

    public function test_version_changes_with_everything_a_display_has_to_load_again(): void
    {
        $this->putJson('/api/events/1/screens/1', ['slideshow' => 11])->assertOk();
        [$first, $second, $hidden] = DB::table('slide')->orderByRaw("name = 'Aus'")->orderBy('order')->pluck('id')->all();

        $version = $this->version();
        $this->assertSame($version, $this->version());
        $this->getJson('/api/carousel/1/screens/1')->assertJsonPath('slideshow.version', $version);

        $changes = [
            'content' => fn () => $this->putJson("/api/slides/$first", ['content' => '{"a":1}']),
            'slide time' => fn () => $this->putJson("/api/slides/$first", ['transition_time' => 7]),
            'logos' => fn () => $this->putJson('/api/slideshow/11', ['show_event_logos' => false]),
            'slideshow time' => fn () => $this->putJson('/api/slideshow/11', ['transition_time' => 30]),
            'order' => fn () => $this->putJson('/api/slideshow/11/updateOrder', ['slide_ids' => [$second, $first, $hidden]]),
            'switched on' => fn () => $this->putJson("/api/slides/$hidden", ['active' => 1]),
            'deleted' => fn () => $this->deleteJson("/api/slides/$second"),
        ];
        foreach ($changes as $what => $change) {
            $change()->assertOk();
            $this->assertNotSame($version, $this->version(), $what);
            $version = $this->version();
        }

        $this->putJson("/api/slides/$first", ['name' => 'Neuer Name'])->assertOk();
        $this->putJson("/api/slides/$hidden", ['active' => 0])->assertOk();
        $withoutHidden = $this->version();
        $this->putJson("/api/slides/$hidden", ['content' => '{"b":2}'])->assertOk();
        $this->assertSame($withoutHidden, $this->version());
    }

    public function test_an_empty_slideshow_gets_its_slides_from_the_caller(): void
    {
        $id = $this->postJson('/api/slideshow/1', ['empty' => true, 'name' => 'Alle Templates'])
            ->assertOk()
            ->assertJsonPath('slideshow.name', 'Alle Templates')
            ->assertJsonPath('slideshow.transition_time', 10)
            ->assertJsonPath('slideshow.show_season_logo', true)
            ->assertJsonPath('slideshow.show_qr_code', false)
            ->assertJsonPath('slideshow.slides', [])
            ->json('slideshow.id');
        $this->assertSame(0, DB::table('slide')->where('slideshow_id', $id)->count());

        $this->putJson("/api/slideshow/$id/add", ['type' => 'UrlSlideContent', 'content' => '{}', 'order' => 0])->assertOk();
        $this->assertSame(1, DB::table('slide')->where('slideshow_id', $id)->count());

        $this->postJson('/api/slideshow/2', ['empty' => true])->assertForbidden();
    }

    public function test_foreign_slides_are_closed(): void
    {
        $slide = DB::table('slide')->insertGetId(
            ['name' => 'F', 'type' => 'X', 'content' => '{}', 'order' => 0, 'slideshow_id' => 20, 'active' => true],
        );

        $this->getJson("/api/slides/$slide")->assertForbidden();
        $this->putJson("/api/slides/$slide", ['active' => 0])->assertForbidden();
        $this->deleteJson("/api/slides/$slide")->assertForbidden();
        $this->getJson('/api/slideshow/2')->assertForbidden();
        $this->putJson('/api/slideshow/20', ['name' => 'x'])->assertForbidden();
        $this->putJson('/api/slideshow/20/add', ['type' => 'FabricSlideContent'])->assertForbidden();
        $this->deleteJson('/api/slideshow/20')->assertForbidden();
        $this->postJson("/api/slides/$slide/copy", ['slideshow_id' => 10, 'order' => 0])->assertForbidden();
    }

    public function test_foreign_events_and_slideshows_are_closed(): void
    {
        $this->getJson('/api/events/2/screens')->assertForbidden();
        $this->postJson('/api/events/2/screens')->assertForbidden();
        $this->putJson('/api/events/2/screens/1', ['slideshow' => 20])->assertForbidden();
        $this->deleteJson('/api/events/2/screens/2')->assertForbidden();
        $this->putJson('/api/events/1/screens/1', ['slideshow' => 20])->assertUnprocessable();
        $this->putJson('/api/events/1/screens/5', ['slideshow' => 10])->assertNotFound();
    }

    private function shownOn(int $number): ?int
    {
        return $this->getJson("/api/carousel/1/screens/$number/state")->assertOk()->json('slideshow_id');
    }

    private function version(): ?string
    {
        return $this->getJson('/api/carousel/1/screens/1/state')->assertOk()->json('version');
    }

    private function createSchema(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['event_screen', 'slide', 'slideshow', 'event_program', 'm_first_program', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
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
        Schema::create('slideshow', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('event');
            $table->integer('transition_time')->default(15);
            $table->boolean('standard')->nullable();
            $table->unique(['event', 'standard']);
        });
        Schema::create('slide', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('type');
            $table->text('content');
            $table->integer('order')->default(0);
            $table->unsignedInteger('slideshow_id');
            $table->boolean('active')->default(true);
            $table->integer('transition_time')->default(0);
        });
        Schema::enableForeignKeyConstraints();
        (require database_path('migrations/2026_12_25_120000_create_event_screen_table.php'))->up();
        (require database_path('migrations/2026_12_30_120000_add_livestream_to_event_screen.php'))->up();
        (require database_path('migrations/2027_01_02_120000_add_order_and_frame_to_slideshow.php'))->up();
    }
}
