<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Http\Controllers\Api\PublishController;
use App\Services\ActivityFetcherService;
use App\Services\CalendarFeedService;
use App\Services\VolunteerTeams;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

class VolunteerTeamsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        GeneratorSchema::create();
        Schema::create('table_event', function ($table) {
            foreach (['event', 'first_program', 'table_number', 'table_name'] as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    public static function programs(): array
    {
        return [
            'Challenge with robot check' => [3, 'r_match', 'r_check', 3, [
                'c_mode' => 1, 'c_teams' => 15, 'j_lanes' => 5, 'r_tables' => 4, 'r_robot_check' => 1,
            ]],
            'Future with alliance talk' => [8, 'f8_r_match', 'f8_r_alliance', 4, [
                'f8_mode' => 1, 'f8_teams' => 9, 'f8_lanes' => 3, 'f8_fields' => 2, 'f8_r_rounds' => 4, 'f8_r_alliance_meeting' => 1,
            ]],
        ];
    }

    #[DataProvider('programs')]
    public function test_every_empty_place_is_rated_and_stays_empty_for_scoring(int $program, string $match, string $before, int $rounds, array $params): void
    {
        $plan = $this->generate($program, $params);

        $open = $this->open($plan);
        $this->assertSame(range(0, $rounds), $open->pluck('round')->map(fn ($round) => (int) $round)->sort()->values()->all());
        $this->assertSame($rounds + 1, DB::table('match')->whereNotNull('volunteer_fit')->count());

        foreach ($open as $row) {
            $this->assertContains($row->volunteer_fit, ['ok', 'tight', 'later', 'none']);
            $this->assertSame($row->volunteer_fit === 'none', $row->volunteer_team === null);
            $this->assertNotContains($row->volunteer_team, [$row->table_1_team, $row->table_2_team]);
        }

        // The same teams at the match and at what comes right before it.
        $expected = $open->pluck('volunteer_team')->filter()->map(fn ($team) => (int) $team)->sort()->values()->all();
        $this->assertNotSame([], $expected);
        foreach ([$match, $before] as $code) {
            $activities = $this->activities($plan)->where('code', $code);
            $named = $activities->whereNotNull('volunteer_team');
            $this->assertEqualsCanonicalizing($expected, $named->pluck('volunteer_team')->map(fn ($team) => (int) $team)->all());
            foreach ($named as $row) {
                $this->assertSame(0, (int) $row->table_1_team * (int) $row->table_2_team);
            }
        }
    }

    public function test_nothing_happens_with_an_even_number_of_teams(): void
    {
        $this->generate(3, ['c_mode' => 1, 'c_teams' => 16, 'j_lanes' => 4, 'r_tables' => 4]);

        $this->assertSame(0, DB::table('match')->whereNotNull('volunteer_fit')->count());
        $this->assertSame(0, DB::table('activity')->whereNotNull('volunteer_team')->count());
    }

    public function test_teams_that_are_out_are_not_proposed(): void
    {
        $plan = $this->generate(...$this->challenge());
        $before = $this->open($plan)->firstWhere('volunteer_team', '!=', null);
        $this->team($plan, 3, (int) $before->volunteer_team, 'Weg', noshow: 1);

        app(VolunteerTeams::class)->assign($plan);

        $this->assertFalse($this->open($plan)->pluck('volunteer_team')->contains($before->volunteer_team));
    }

    public function test_choice_by_hand(): void
    {
        $plan = $this->generate(...$this->challenge());
        $row = $this->open($plan)->last();
        $service = app(VolunteerTeams::class);
        $candidates = $service->candidates((int) $row->id);
        $this->assertSame((int) $row->volunteer_team, array_key_first(array_intersect_key($candidates, [(int) $row->volunteer_team => 1])));

        $other = array_key_last($candidates);
        $service->set((int) $row->id, $other);
        $saved = DB::table('match')->where('id', $row->id)->first();
        $this->assertSame([$other, $candidates[$other]['fit']], [(int) $saved->volunteer_team, $saved->volunteer_fit]);
        $this->assertGreaterThan(0, DB::table('activity')->where('volunteer_team', $other)->count());

        $service->set((int) $row->id, null);
        $this->assertNull(DB::table('match')->where('id', $row->id)->value('volunteer_team'));

        $this->expectException(\InvalidArgumentException::class);
        $service->set((int) $row->id, (int) $row->table_1_team + (int) $row->table_2_team);
    }

    public function test_outputs_name_the_team_only_once_it_is_public(): void
    {
        $plan = $this->generate(...$this->challenge());
        $row = $this->open($plan)->firstWhere('volunteer_team', '!=', null);
        $this->team($plan, 3, (int) $row->volunteer_team, 'Tech Team');
        $event = DB::table('plan')->where('id', $plan)->value('event');
        DB::table('publication')->insert(['event' => $event, 'level' => 1, 'last_change' => '2027-01-01 10:00:00', 'volunteer_public' => 0]);

        $hidden = $this->fetch($plan);
        $this->assertCount(0, $hidden->filter(fn ($activity) => $activity->table_1_volunteer || $activity->table_2_volunteer));
        $this->assertFalse($hidden->contains(fn ($activity) => str_contains($activity->table_1_team_name.$activity->table_2_team_name, 'ohne Wertung')));

        DB::table('publication')->update(['volunteer_public' => 1]);
        $public = $this->fetch($plan);
        $this->assertSame(
            DB::table('activity')->whereNotNull('volunteer_team')->count(),
            $public->filter(fn ($activity) => $activity->table_1_volunteer || $activity->table_2_volunteer)->count(),
        );
        $named = $public->first(fn ($activity) => $activity->table_1_team_name === 'Tech Team (ohne Wertung)'
            || $activity->table_2_team_name === 'Tech Team (ohne Wertung)');
        $this->assertNotNull($named);
        $side = $named->table_1_volunteer ? 1 : 2;
        $this->assertSame((int) $row->volunteer_team, (int) $named->{"table_{$side}_team"});
        $this->assertFalse($named->{'table_'.(3 - $side).'_volunteer'});
        $this->assertFalse(property_exists($named, 'volunteer_team'));

        // Own scored matches keep the plain name.
        $this->assertTrue($public->contains(fn ($activity) => $activity->table_1_team_name === 'Tech Team' || $activity->table_2_team_name === 'Tech Team'));
    }

    public function test_the_switch_survives_a_change_of_the_level(): void
    {
        $event = DB::table('event')->insertGetId(['date' => '2027-01-16']);
        Schema::table('event', fn ($table) => $table->string('publication_preview_level')->nullable());
        DB::table('publication')->insert(['event' => $event, 'level' => 1, 'last_change' => '2026-01-01 10:00:00', 'volunteer_public' => 1]);
        $this->mock(CalendarFeedService::class, fn ($mock) => $mock->shouldReceive('tryRebuildOne'));

        app(PublishController::class)->setPublicationLevel($event, Request::create('/', 'POST', ['level' => 4]));

        $this->assertSame(1, (int) DB::table('publication')->where('level', 4)->value('volunteer_public'));
    }

    private function challenge(): array
    {
        return [3, self::programs()['Challenge with robot check'][4]];
    }

    private function generate(int $program, array $params): int
    {
        $plan = GeneratorSchema::plan([$program], $params);
        PlanGeneratorCore::generate($plan);

        return $plan;
    }

    private function open(int $plan): Collection
    {
        return DB::table('match')->where('plan', $plan)
            ->where(fn ($query) => $query->where('table_1_team', 0)->orWhere('table_2_team', 0))
            ->orderBy('round')->get();
    }

    private function activities(int $plan): Collection
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)
            ->get(['d.code', 'a.table_1_team', 'a.table_2_team', 'a.volunteer_team']);
    }

    private function fetch(int $plan): Collection
    {
        return app(ActivityFetcherService::class)->fetchActivities($plan, includeTeamNames: true, include_past: true);
    }

    private function team(int $plan, int $program, int $number, string $name, int $noshow = 0): void
    {
        $team = DB::table('team')->insertGetId([
            'event' => DB::table('plan')->where('id', $plan)->value('event'), 'first_program' => $program, 'name' => $name,
        ]);
        DB::table('team_plan')->insert(['plan' => $plan, 'team' => $team, 'team_number_plan' => $number, 'noshow' => $noshow]);
    }
}
