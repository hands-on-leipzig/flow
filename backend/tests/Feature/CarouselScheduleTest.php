<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Schedule slides ask by event, so they survive a plan that is deleted and created anew. */
class CarouselScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        foreach (['plan', 'event_program', 'm_first_program', 'event'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->date('date');
            $table->integer('days')->default(1);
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
        Schema::create('plan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
        });
        DB::table('event')->insert([['id' => 1, 'date' => '2027-01-30'], ['id' => 2, 'date' => '2027-01-30']]);
        DB::table('plan')->insert([['id' => 5, 'event' => 1], ['id' => 6, 'event' => 2]]);
    }

    public function test_the_current_plan_of_the_event_is_used(): void
    {
        foreach (['now', 'next', 'upcoming'] as $window) {
            $this->assertSame(5, $this->planShown($window));
        }

        DB::table('plan')->where('id', 5)->delete();
        DB::table('plan')->insert(['id' => 9, 'event' => 1]);

        $this->assertSame(9, $this->planShown('now'));
    }

    public function test_an_event_without_a_plan_gets_an_empty_list_and_no_plan(): void
    {
        DB::table('plan')->where('event', 1)->delete();

        $this->travelTo('2026-12-01 09:15:00');
        $this->getJson('/api/carousel/1/schedule/now')
            ->assertOk()
            ->assertExactJson(['plan_id' => null, 'pivot' => '2027-01-30 10:15:00', 'groups' => []]);
        $this->assertSame(0, DB::table('plan')->where('event', 1)->count());
    }

    public function test_unknown_events_and_windows_are_not_found(): void
    {
        $this->getJson('/api/carousel/3/schedule/now')->assertNotFound();
        $this->getJson('/api/carousel/1/schedule/full')->assertNotFound();
    }

    private function planShown(string $window): ?int
    {
        return $this->getJson("/api/carousel/1/schedule/$window?joint=0&programs=")->assertOk()->json('plan_id');
    }
}
