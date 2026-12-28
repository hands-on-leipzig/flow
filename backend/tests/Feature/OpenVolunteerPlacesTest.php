<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Services\ActivityFetcherService;
use App\Services\AudienceSchedule;
use App\Services\PublicPlanService;
use App\Services\VolunteerTeams;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** The empty places of a generated plan with 15 Challenge teams, as the visitors' "volunteers wanted" line lists them. */
class OpenVolunteerPlacesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        GeneratorSchema::create();
    }

    public function test_every_empty_place_is_open_while_the_volunteers_are_not_released(): void
    {
        $plan = $this->generate();
        $places = app(VolunteerTeams::class)->openPlaces($plan);

        $this->assertNotEmpty($places);
        $this->assertSame(
            DB::table('match')->where('plan', $plan)->whereNotNull('volunteer_fit')->count(),
            count($places),
            'one open place for every match with an empty side',
        );
        foreach ($places as $place) {
            $this->assertSame(3, $place['program']);
            $this->assertGreaterThanOrEqual(1, $place['table']);
            $this->assertGreaterThanOrEqual(1, $place['opponent']);
            $this->assertLessThan($place['end'], $place['start']);
        }
    }

    public function test_released_places_with_a_team_are_not_open_but_those_without_stay(): void
    {
        $plan = $this->generate();
        $teams = app(VolunteerTeams::class);
        $all = count($teams->openPlaces($plan));
        $named = DB::table('match')->where('plan', $plan)->whereNotNull('volunteer_fit')->where('volunteer_team', '>=', 1)->count();
        $this->assertGreaterThan(0, $named, 'the generator proposes a team for at least one place');

        $event = DB::table('plan')->where('id', $plan)->value('event');
        DB::table('publication')->insert(['event' => $event, 'level' => 4, 'last_change' => now(), 'volunteer_public' => 1]);

        $this->assertSame($all - $named, count($teams->openPlaces($plan)));
    }

    public function test_the_public_list_needs_the_online_schedule_and_drops_places_that_are_over(): void
    {
        $plan = $this->generate();
        // Tables the public service reads for names that the generator does not need.
        Schema::create('room', function ($table) {
            $table->integer('id')->primary();
            $table->string('name')->nullable();
            $table->string('navigation_instruction')->nullable();
            $table->boolean('is_accessible')->nullable();
        });
        Schema::create('table_event', function ($table) {
            $table->integer('event');
            $table->integer('first_program');
            $table->integer('table_number');
            $table->string('table_name')->nullable();
        });
        foreach ([['team', 'location'], ['team', 'organization'], ['team', 'team_number_hot'], ['team_plan', 'room'], ['team_plan', 'noshow']] as [$name, $column]) {
            if (! Schema::hasColumn($name, $column)) {
                Schema::table($name, fn ($table) => $table->string($column)->nullable());
            }
        }
        // The full fetcher needs rooms, slides and more; the rows of the activities are enough for this test.
        $this->app->instance(AudienceSchedule::class, new class(app(ActivityFetcherService::class)) extends AudienceSchedule
        {
            public function rows(int $planId, array $roles, ?int $roomId): Collection
            {
                return DB::table('activity as a')
                    ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
                    ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
                    ->where('ag.plan', $planId)
                    ->selectRaw("a.id as activity_id, ag.id as activity_group_id, a.start as start_time, a.end as end_time,
                        atd.code as activity_type_code, 'M' as activity_name, 'P' as program_name, null as lane, null as team,
                        a.table_1, a.table_1_team, a.table_2, a.table_2_team")
                    ->orderBy('a.start')
                    ->get();
            }
        });
        $event = (int) DB::table('plan')->where('id', $plan)->value('event');
        $service = app(PublicPlanService::class);

        DB::table('publication')->insert(['event' => $event, 'level' => 3, 'last_change' => now(), 'volunteer_public' => 0]);
        $this->assertSame([], $service->openVolunteerPlaces($plan, '2000-01-01 00:00')['places']);

        DB::table('publication')->insert(['event' => $event, 'level' => 4, 'last_change' => now()->addSecond(), 'volunteer_public' => 0]);
        $before = $service->openVolunteerPlaces($plan, '2000-01-01 00:00')['places'];
        $this->assertNotEmpty($before);
        $this->assertArrayHasKey('table_label', $before[0]);
        $this->assertArrayHasKey('opponent_label', $before[0]);
        foreach ($before as $place) {
            $group = $place['group'];
            $this->assertNotNull($group, 'the click opens the group of the check and the match');
            $this->assertCount(2, $group['activities']);
            $empty = array_filter(array_map(
                fn (array $activity): bool => $activity['table_1_empty'] || $activity['table_2_empty'],
                $group['activities'],
            ));
            $this->assertCount(2, $empty, 'the empty place is marked on the check and on the match');
            $this->assertSame($place['start'], $group['activities'][1]['start_time']);
        }

        $this->assertSame([], $service->openVolunteerPlaces($plan, '2100-01-01 00:00')['places'], 'matches that are over are gone');
    }

    private function generate(): int
    {
        $plan = GeneratorSchema::plan([3], [
            'c_mode' => 1, 'c_teams' => 15, 'j_lanes' => 5, 'r_tables' => 4, 'r_robot_check' => 1,
        ]);
        PlanGeneratorCore::generate($plan);

        return $plan;
    }
}
