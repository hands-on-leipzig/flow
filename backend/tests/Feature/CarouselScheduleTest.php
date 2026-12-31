<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SignsKeycloakTokens;
use Tests\TestCase;

/** Schedule slides ask by event, so they survive a plan that is deleted and created anew. */
class CarouselScheduleTest extends TestCase
{
    use SignsKeycloakTokens;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        foreach (['publication', 'event_user_access', 'user', 'plan', 'event_program', 'm_first_program', 'event'] as $table) {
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
        Schema::create('publication', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->integer('level');
            $table->dateTime('last_change')->nullable();
        });
        Schema::create('user', function (Blueprint $table) {
            $table->increments('id');
            $table->string('subject');
        });
        Schema::create('event_user_access', function (Blueprint $table) {
            $table->unsignedInteger('user');
            $table->unsignedInteger('event');
            $table->boolean('can_flow');
        });
        DB::table('user')->insert(['id' => 7, 'subject' => 'organiser']);
        DB::table('event_user_access')->insert(['user' => 7, 'event' => 1, 'can_flow' => true]);
        DB::table('event')->insert([['id' => 1, 'date' => '2027-01-30'], ['id' => 2, 'date' => '2027-01-30']]);
        DB::table('plan')->insert([['id' => 5, 'event' => 1], ['id' => 6, 'event' => 2]]);
    }

    public function test_the_current_plan_of_the_event_is_used(): void
    {
        $this->publish(4);
        foreach (['now', 'next', 'upcoming'] as $window) {
            $this->assertSame(5, $this->planShown($window));
        }

        DB::table('plan')->where('id', 5)->delete();
        DB::table('plan')->insert(['id' => 9, 'event' => 1]);

        $this->assertSame(9, $this->planShown('now'));
    }

    public function test_displays_show_the_schedule_on_the_days_of_the_event_without_publication(): void
    {
        DB::table('event')->where('id', 1)->update(['days' => 2]);
        // UTC; in Berlin the days change one hour earlier.
        $times = [
            '2027-01-29 22:59:00' => null,
            '2027-01-29 23:00:00' => 5,
            '2027-01-31 22:59:00' => 5,
            '2027-01-31 23:00:00' => null,
        ];
        foreach ($times as $time => $plan) {
            $this->travelTo($time);
            foreach (['now', 'next', 'upcoming'] as $window) {
                $this->assertSame($plan, $this->planShown($window), "$window $time");
            }
        }
    }

    public function test_after_the_event_the_reason_makes_no_promise(): void
    {
        $this->travelTo('2027-02-01 09:15:00');

        $this->getJson('/api/carousel/1/schedule/now')->assertOk()->assertJsonPath('notice', 'Der Zeitplan ist nicht veröffentlicht.');
    }

    public function test_before_the_event_the_publication_or_a_login_decides(): void
    {
        $this->travelTo('2026-12-01 09:15:00');
        $this->publish(3);
        $this->getJson('/api/carousel/1/schedule/now')
            ->assertOk()
            ->assertExactJson([
                'plan_id' => null,
                'pivot' => '2027-01-30 10:15:00',
                'groups' => [],
                'notice' => 'Der Zeitplan ist noch nicht veröffentlicht. An den Veranstaltungstagen erscheint er hier von selbst.',
            ]);

        $organiser = $this->bearerFor('organiser');
        $this->assertSame(5, $this->getJson('/api/carousel/1/schedule/now?joint=0&programs=', $organiser)->assertOk()->json('plan_id'));
        $this->assertNull($this->getJson('/api/carousel/2/schedule/now?joint=0&programs=', $organiser)->assertOk()->json('plan_id'));

        $this->publish(4);
        $this->assertSame(5, $this->planShown('now'));
    }

    public function test_an_event_without_a_plan_gets_an_empty_list_and_no_plan(): void
    {
        $this->publish(4);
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

    private function publish(int $level): void
    {
        DB::table('publication')->insert(['event' => 1, 'level' => $level]);
    }

    private function planShown(string $window): ?int
    {
        return $this->getJson("/api/carousel/1/schedule/$window?joint=0&programs=")->assertOk()->json('plan_id');
    }
}
