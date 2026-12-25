<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class EventScreenTest extends TestCase
{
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

    public function test_every_event_has_screen_one_showing_the_first_slideshow(): void
    {
        $this->getJson('/api/events/1/screens')
            ->assertOk()
            ->assertExactJson([
                'screens' => [['number' => 1, 'name' => 'Bildschirm 1', 'slideshow_id' => 10]],
                'slideshows' => [['id' => 10, 'name' => 'Vormittag'], ['id' => 11, 'name' => 'Finale']],
            ]);
        $this->assertSame(10, $this->shownOn(1));
        $this->assertSame(0, DB::table('event_screen')->count());
    }

    public function test_screens_switch_independently(): void
    {
        $this->postJson('/api/events/1/screens')
            ->assertOk()
            ->assertJsonPath('screens.1', ['number' => 2, 'name' => 'Bildschirm 2', 'slideshow_id' => 10]);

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
            ->assertJsonPath('screens.0', ['number' => 1, 'name' => 'Foyer', 'slideshow_id' => 11]);
        $this->putJson('/api/events/1/screens/1', ['name' => ''])->assertUnprocessable();
    }

    public function test_deleted_screen_or_slideshow_falls_back_to_the_first_slideshow(): void
    {
        $this->postJson('/api/events/1/screens')->assertOk();
        $this->putJson('/api/events/1/screens/1', ['slideshow' => 11])->assertOk();
        $this->putJson('/api/events/1/screens/2', ['slideshow' => 11])->assertOk();

        $this->deleteJson('/api/events/1/screens/2')->assertOk()->assertJsonCount(1, 'screens');
        $this->assertSame(10, $this->shownOn(2));
        $this->deleteJson('/api/events/1/screens/1')->assertUnprocessable();

        $this->deleteJson('/api/slideshow/11')->assertOk();
        $this->assertSame(10, $this->shownOn(1));
    }

    public function test_event_without_slideshow_shows_nothing(): void
    {
        DB::table('slideshow')->delete();

        $this->assertNull($this->shownOn(1));
        $this->getJson('/api/carousel/1/screens/1')->assertOk()->assertExactJson(['slideshow' => null]);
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
        });
        Schema::create('slide', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('type');
            $table->text('content');
            $table->integer('order')->default(0);
            $table->unsignedInteger('slideshow_id');
            $table->boolean('active')->default(true);
        });
        Schema::enableForeignKeyConstraints();
        (require database_path('migrations/2026_12_25_120000_create_event_screen_table.php'))->up();
    }
}
