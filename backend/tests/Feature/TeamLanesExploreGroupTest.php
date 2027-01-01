<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** The team slide tells the two Explore groups of a day apart, as soon as the schedule may be shown. */
class TeamLanesExploreGroupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        foreach (['organization', 'location'] as $column) {
            if (! Schema::hasColumn('team', $column)) {
                Schema::table('team', fn (Blueprint $table) => $table->string($column)->nullable());
            }
        }

        DB::table('event')->insert(['id' => 1, 'name' => 'Test', 'date' => '2027-01-23', 'level' => 1, 'days' => 1]);
        DB::table('plan')->insert(['id' => 5, 'event' => 1, 'name' => 'Zeitplan']);
        // Two places in the morning, two in the afternoon; "Alt" has a number beyond them, "Neu" none at all.
        foreach ([[1, 2, 'Anna', 3], [2, 2, 'Berta', 1], [3, 2, 'Clara', 2], [4, 2, 'Alt', 5], [5, 2, 'Neu', null], [6, 3, 'Dora', 1]] as [$id, $program, $name, $number]) {
            DB::table('team')->insert(['id' => $id, 'event' => 1, 'first_program' => $program, 'name' => $name]);
            if ($number !== null) {
                DB::table('team_plan')->insert(['plan' => 5, 'team' => $id, 'team_number_plan' => $number, 'noshow' => 0]);
            }
        }
        $this->counts(2, 2);
        Carbon::setTestNow('2027-01-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_published_schedule_tells_morning_and_afternoon_apart(): void
    {
        $this->publish(4);

        $this->assertSame(
            ['Alt' => null, 'Anna' => 2, 'Berta' => 1, 'Clara' => 1, 'Neu' => null, 'Dora' => null],
            $this->halfDays(),
        );
    }

    public function test_guests_do_not_learn_the_half_day_before_the_schedule_is_published(): void
    {
        $this->publish(3);
        $this->assertSame([null], array_values(array_unique($this->halfDays())));

        Carbon::setTestNow('2027-01-23 08:00:00');
        $this->assertSame(2, $this->halfDays()['Anna'], 'Displays show it on the day of the event.');
    }

    public function test_one_group_or_no_plan_stays_one_list(): void
    {
        $this->publish(4);
        $this->counts(4, 0);
        $this->assertSame([null], array_values(array_unique($this->halfDays())));

        $this->counts(0, 4);
        $this->assertSame([null], array_values(array_unique($this->halfDays())));

        DB::table('plan')->delete();
        $this->assertCount(6, $this->halfDays());
    }

    /** @return array<string, int|null> */
    private function halfDays(): array
    {
        $lanes = $this->getJson('/api/events/1/team-lanes')->assertOk()->json('lanes');

        return collect($lanes)->flatMap(fn ($lane) => $lane['teams'])->pluck('explore_group', 'name')->all();
    }

    private function counts(int $morning, int $afternoon): void
    {
        foreach (['e1_teams' => $morning, 'e2_teams' => $afternoon] as $name => $value) {
            $parameter = DB::table('m_parameter')->where('name', $name)->value('id');
            DB::table('plan_param_value')->updateOrInsert(['plan' => 5, 'parameter' => $parameter], ['set_value' => $value]);
        }
    }

    private function publish(int $level): void
    {
        DB::table('publication')->insert(['event' => 1, 'level' => $level, 'last_change' => '2027-01-01 00:00:00']);
    }
}
