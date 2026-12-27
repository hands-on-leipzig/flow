<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Http\Controllers\Api\PlanExportController;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\Event;
use App\Models\User;
use App\Services\CockpitService;
use App\Services\CockpitVolunteerService;
use App\Services\SeasonService;
use App\Services\VolunteerTeams;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

class CockpitVolunteerTest extends TestCase
{
    private const CHALLENGE = ['c_mode' => 1, 'c_teams' => 15, 'j_lanes' => 5, 'r_tables' => 4, 'r_robot_check' => 1];

    private const FUTURE = ['f8_mode' => 1, 'f8_teams' => 9, 'f8_lanes' => 3, 'f8_fields' => 2, 'f8_r_rounds' => 4, 'f8_r_alliance_meeting' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        GeneratorSchema::create();
        Schema::table('event', function ($table) {
            $table->string('slug')->nullable();
            $table->string('season')->nullable();
            $table->boolean('cockpit_enabled')->default(false);
        });
    }

    public static function programs(): array
    {
        return ['Challenge' => [3, self::CHALLENGE, 3], 'Future' => [8, self::FUTURE, 4]];
    }

    #[DataProvider('programs')]
    public function test_one_place_per_round_with_real_names(int $program, array $params, int $rounds): void
    {
        [$event, $plan] = $this->event($program, $params);

        $state = $this->state($event);

        $this->assertFalse($state['public']);
        $this->assertCount(1, $state['programs']);
        $section = $state['programs'][0];
        $this->assertSame(range(0, $rounds), array_column($section['places'], 'round'));
        $names = array_column($section['teams'], 'name', 'number');
        $this->assertSame('Team Nr. 1', $names[1]);
        foreach ($section['places'] as $place) {
            $match = DB::table('match')->find($place['match']);
            $this->assertSame((int) $match->table_1_team + (int) $match->table_2_team, $place['opponent']);
            $this->assertNotContains($place['opponent'], $place['possible']);
            // Right after the generator the proposal is what is stored.
            $this->assertSame($place['proposal'], $place['team']);
        }
        $this->assertSame($plan, (int) DB::table('match')->where('id', $section['places'][0]['match'])->value('plan'));
    }

    public function test_an_even_number_of_teams_has_nothing_to_show(): void
    {
        [$event] = $this->event(3, ['c_mode' => 1, 'c_teams' => 16, 'j_lanes' => 4, 'r_tables' => 4]);

        $this->assertSame([], $this->state($event)['programs']);
    }

    public function test_choice_keeps_the_proposal_visible_and_the_place_empty_for_scoring(): void
    {
        [$event, $plan] = $this->event(3, self::CHALLENGE);
        $this->actingAsUser([$event->id]);
        $place = $this->placeWithChoice($event);
        $other = $this->otherThan($place);
        $url = "/api/events/{$event->id}/cockpit/volunteers/{$place['match']}";

        $saved = $this->putJson($url, ['team' => $other])->assertOk()->json('programs.0.places');
        $saved = collect($saved)->firstWhere('match', $place['match']);
        $this->assertSame([$other, $place['proposal']], [$saved['team'], $saved['proposal']]);

        $match = DB::table('match')->find($place['match']);
        $this->assertSame(0, (int) $match->table_1_team * (int) $match->table_2_team);
        $handover = app(PlanExportController::class)->matchTeams($plan, $place['round'])->getData(true)['matches'];
        $handover = collect($handover)->firstWhere('match_no', $match->match_no);
        $this->assertTrue($handover['team_1'] === null || $handover['team_2'] === null);

        $this->putJson($url, ['team' => null])->assertOk();
        $this->assertNull(DB::table('match')->where('id', $place['match'])->value('volunteer_team'));
        $this->putJson($url, [])->assertUnprocessable();
    }

    public function test_teams_that_cannot_play_are_refused(): void
    {
        [$event, $plan] = $this->event(3, self::CHALLENGE);
        $this->actingAsUser([$event->id]);
        $place = $this->placeWithChoice($event);
        $url = "/api/events/{$event->id}/cockpit/volunteers/{$place['match']}";
        $busy = array_diff(range(1, 15), $place['possible'], [$place['opponent']]);
        $this->assertNotSame([], $busy);

        $this->putJson($url, ['team' => $place['opponent']])->assertUnprocessable();
        $this->putJson($url, ['team' => reset($busy)])->assertUnprocessable();

        // Chosen and then out: stays, marked, but nobody can choose it again.
        $this->noShow($plan, $place['team']);
        $section = $this->state($event)['programs'][0];
        $now = collect($section['places'])->firstWhere('match', $place['match']);
        $this->assertSame($place['team'], $now['team']);
        $this->assertNotContains($place['team'], $now['possible']);
        $this->assertNotSame($place['team'], $now['proposal']);
        $this->assertTrue(collect($section['teams'])->firstWhere('number', $place['team'])['noshow']);
        $this->putJson($url, ['team' => $place['team']])->assertUnprocessable();
    }

    public function test_only_matches_of_the_own_event(): void
    {
        [$event] = $this->event(3, self::CHALLENGE);
        [$other] = $this->event(3, self::CHALLENGE);
        $foreign = $this->placeWithChoice($other)['match'];
        $this->actingAsUser([$event->id]);

        $this->getJson("/api/events/{$other->id}/cockpit/volunteers")->assertForbidden();
        $this->putJson("/api/events/{$other->id}/cockpit/volunteers/public", ['enabled' => true])->assertForbidden();
        $this->putJson("/api/events/{$event->id}/cockpit/volunteers/$foreign", ['team' => null])->assertNotFound();
    }

    public function test_the_switch_changes_the_latest_publication_only(): void
    {
        [$event, $plan] = $this->event(3, self::CHALLENGE);
        $this->actingAsUser([$event->id]);
        DB::table('publication')->insert([
            ['event' => $event->id, 'level' => 2, 'last_change' => '2027-01-01 10:00:00', 'volunteer_public' => 0],
            ['event' => $event->id, 'level' => 4, 'last_change' => '2027-01-02 10:00:00', 'volunteer_public' => 0],
        ]);

        $this->putJson("/api/events/{$event->id}/cockpit/volunteers/public", ['enabled' => true])
            ->assertOk()->assertJsonPath('public', true);

        $this->assertTrue(app(VolunteerTeams::class)->isPublic($plan));
        $rows = DB::table('publication')->orderBy('id')->get();
        $this->assertSame(['2', '4'], $rows->pluck('level')->map(fn ($level) => (string) $level)->all());
        $this->assertSame([0, 1], $rows->pluck('volunteer_public')->map(fn ($on) => (int) $on)->all());
        $this->assertSame('2027-01-02 10:00:00', $rows[1]->last_change);

        app(CockpitVolunteerService::class)->withdraw($event);
        $this->assertFalse(app(VolunteerTeams::class)->isPublic($plan));
        $this->assertGreaterThan(0, DB::table('match')->whereNotNull('volunteer_team')->count());
    }

    public function test_the_switch_works_before_the_first_publication(): void
    {
        [$event] = $this->event(3, self::CHALLENGE);
        $service = app(CockpitVolunteerService::class);

        $service->withdraw($event);
        $this->assertSame(0, DB::table('publication')->count());

        $this->assertTrue($service->publish($event, true)['public']);
        $this->assertSame([1], DB::table('publication')->pluck('level')->map(fn ($level) => (int) $level)->all());
    }

    public function test_the_app_needs_the_pin_session(): void
    {
        [$event] = $this->event(3, self::CHALLENGE);
        $season = SeasonService::currentSeasonId();
        DB::table('event')->where('id', $event->id)->update(['slug' => 'demo', 'season' => $season, 'cockpit_enabled' => true]);
        $place = $this->placeWithChoice($event);
        $token = ['X-Cockpit-Token' => app(CockpitService::class)->makeSessionToken($event)];

        $this->getJson('/api/cockpit/demo/volunteers')->assertUnauthorized();
        $this->putJson('/api/cockpit/demo/volunteers/public', ['enabled' => true])->assertUnauthorized();
        $this->putJson("/api/cockpit/demo/volunteers/{$place['match']}", ['team' => null])->assertUnauthorized();

        $this->getJson('/api/cockpit/demo/volunteers', $token)->assertOk()->assertJsonCount(4, 'programs.0.places');
        $this->putJson('/api/cockpit/demo/volunteers/public', ['enabled' => true], $token)->assertOk()->assertJsonPath('public', true);
        $this->putJson("/api/cockpit/demo/volunteers/{$place['match']}", ['team' => $this->otherThan($place)], $token)->assertOk();
    }

    /** @return array{0: Event, 1: int} */
    private function event(int $program, array $params): array
    {
        $plan = GeneratorSchema::plan([$program], $params);
        $event = (int) DB::table('plan')->where('id', $plan)->value('event');
        foreach (range(1, $params['c_teams'] ?? $params['f8_teams']) as $number) {
            $team = DB::table('team')->insertGetId(['event' => $event, 'first_program' => $program, 'name' => "Team Nr. $number"]);
            DB::table('team_plan')->insert(['plan' => $plan, 'team' => $team, 'team_number_plan' => $number, 'noshow' => 0]);
        }
        PlanGeneratorCore::generate($plan);

        return [Event::findOrFail($event), $plan];
    }

    private function state(Event $event): array
    {
        return app(CockpitVolunteerService::class)->state($event);
    }

    /** A place where a team is set and another one could play. */
    private function placeWithChoice(Event $event): array
    {
        $place = collect($this->state($event)['programs'][0]['places'])
            ->first(fn (array $place) => $place['team'] !== null && count($place['possible']) > 1);
        $this->assertNotNull($place);

        return $place;
    }

    private function otherThan(array $place): int
    {
        return array_values(array_diff($place['possible'], [$place['team']]))[0];
    }

    private function noShow(int $plan, int $number): void
    {
        DB::table('team_plan')->where('plan', $plan)->where('team_number_plan', $number)->update(['noshow' => 1]);
    }

    /** @param  list<int>  $events */
    private function actingAsUser(array $events): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn(false);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => in_array($id, $events, true));
        $this->actingAs($user);
    }
}
