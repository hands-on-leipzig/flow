<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use App\Services\EventAttentionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ActsAsEventUser;
use Tests\TestCase;

/**
 * Who gets through to which event. Event 1 is the own one, event 2 a foreign one.
 * Every kind of id has its own numbers, so a route that reads the wrong parameter fails here.
 */
class RouteAccessTest extends TestCase
{
    use ActsAsEventUser;

    private const OWN = ['event' => 1, 'input' => 1, 'plan' => 11, 'team' => 21, 'room' => 31, 'extra_block' => 41, 'draht' => 51];

    private const FOREIGN = ['event' => 2, 'input' => 2, 'plan' => 12, 'team' => 22, 'room' => 32, 'extra_block' => 42, 'draht' => 52];

    /**
     * Logged-in routes without a guard at the route, on purpose. A trailing * covers everything below.
     * Add a route here only if it checks the event itself or returns no event data.
     */
    private const UNGUARDED = [
        // Check it themselves
        'api/admin/*', // KeycloakJwtMiddleware: admins only
        'api/scor/*', // ScorController: SCORE has its own rights
        'api/slideshow/*',
        'api/slides/*',
        'api/logos',
        'api/logos/*',
        'api/powerpoint/templates', // changes are for admins only
        'api/powerpoint/templates/*',
        // The account itself
        'api/user',
        'api/user/*',
        'api/events/selectable',
        'api/news/*',
        // The same for every event
        'api/calendar-feeds',
        'api/calendar-feeds/*',
        'api/current-season',
        'api/environment',
        'api/help/*',
        'api/mparams',
        'api/parameter',
        'api/parameter/afternoon-programs',
        'api/parameter/condition',
        'api/parameter/lanes-options',
        'api/seasons',
        'api/sharepoint/*',
        'api/table-field-labels',
        'api/visibility/activity-type-categories',
        'api/visibility/activity-types',
        'api/visibility/matrix',
        'api/visibility/roles',
        'api/website-check',
    ];

    private const GUARDS = ['event.access', 'draht-people.access', 'volunteer.access', 'flow.admin'];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->mock(EventAttentionService::class)->shouldIgnoreMissing();
        $this->createSchema();
    }

    public function test_every_logged_in_route_is_guarded_or_exempt_on_purpose(): void
    {
        $guarded = [];
        foreach (self::GUARDS as $guard) {
            foreach ($this->guardedRoutes($guard) as [$route]) {
                $guarded[] = $this->label($route);
            }
        }

        $open = [];
        $used = [];
        foreach ($this->guardedRoutes('keycloak') as [$route]) {
            if (in_array($this->label($route), $guarded, true)) {
                continue;
            }
            $entry = collect(self::UNGUARDED)->first(fn (string $pattern) => Str::is($pattern, $route->uri()));
            $entry === null ? $open[] = $this->label($route) : $used[] = $entry;
        }

        $this->assertSame([], $open, 'Protect these routes with event.access or flow.admin, see EnsureEventAccess.');
        $this->assertSame([], array_values(array_diff(self::UNGUARDED, $used)), 'Exemptions without a route.');
    }

    public function test_guarded_routes_open_for_own_events_and_admins_only(): void
    {
        $routes = $this->guardedRoutes('event.access');
        $this->assertGreaterThan(150, count($routes));
        $this->stubControllers($routes);

        foreach ($routes as [$route, $arguments]) {
            [$source, $name] = $arguments + ['event', 'event'];

            $this->actingAsRegionalPartner();
            $this->assertSame(200, $this->statusOf($route, $source, $name, self::OWN), 'own: '.$this->label($route));
            $this->assertSame(403, $this->statusOf($route, $source, $name, self::FOREIGN), 'foreign: '.$this->label($route));

            $this->actingAsEventUser([], admin: true);
            $this->assertSame(200, $this->statusOf($route, $source, $name, self::FOREIGN), 'admin: '.$this->label($route));
        }
    }

    public function test_unknown_or_malformed_ids_are_refused(): void
    {
        $this->actingAsRegionalPartner();

        $this->deleteJson('/api/teams/999')->assertNotFound();
        foreach (['999', '0', '1abc', '51 '] as $id) {
            $this->getJson('/api/draht/people/'.rawurlencode($id))->assertForbidden();
            $this->postJson('/api/export/name-tags/'.rawurlencode($id))->assertForbidden();
        }
    }

    public function test_an_invited_account_opens_only_its_event(): void
    {
        DB::table('event_user_access')->insert(['user' => 8, 'event' => 1, 'can_flow' => true]);
        $this->actingAs(User::query()->findOrFail(8));

        $this->getJson('/api/events/1/team-fields')->assertOk();
        $this->getJson('/api/events/2/team-fields')->assertForbidden();
    }

    public function test_people_from_draht_are_open_to_flow_and_to_score_results_only(): void
    {
        [$route] = $this->guardedRoutes('draht-people.access')[0];
        $this->stubControllers([[$route, []]]);
        $path = fn (int $drahtId) => "/api/draht/people/$drahtId";

        $this->actingAsRegionalPartner();
        $this->getJson($path(51))->assertOk();
        $this->getJson($path(52))->assertForbidden();

        $this->actingAsEventUser([], admin: true);
        $this->getJson($path(52))->assertOk();

        // SCORE accounts without a FLOW right on the event
        $scorRights = [
            'can_scor_admin' => 200,
            'can_scor_head_referee' => 200,
            'can_scor_head_judge' => 200,
            'can_scor' => 200, // older grants: all rights
            'can_scor_referee' => 403,
            'can_scor_jury' => 403,
        ];
        foreach ($scorRights as $column => $status) {
            DB::table('event_user_access')->where('user', 8)->delete();
            DB::table('event_user_access')->insert(['user' => 8, 'event' => 1, 'can_flow' => false, 'can_scor' => true, $column => true]);
            $this->actingAs(User::query()->findOrFail(8));
            $this->assertSame($status, $this->getJson($path(51))->status(), $column);
            $this->getJson($path(52))->assertForbidden();
        }
    }

    public function test_the_team_list_only_changes_teams_of_the_event_in_the_path(): void
    {
        $this->actingAsRegionalPartner();

        $this->putJson('/api/events/1/teams', ['id' => 21, 'name' => 'Neu'])->assertOk();
        $this->putJson('/api/events/1/teams', ['id' => 22, 'name' => 'Neu'])->assertNotFound();
        $this->postJson('/api/events/1/teams/update-order', ['program' => 'CHALLENGE', 'order' => [['team_id' => 22, 'order' => 1]]])
            ->assertUnprocessable();
        $this->deleteJson('/api/teams/22')->assertForbidden();

        $this->assertSame([21 => 'Neu', 22 => 'Fremd'], DB::table('team')->orderBy('id')->pluck('name', 'id')->all());
    }

    public function test_rooms_teams_and_blocks_of_other_events_cannot_be_assigned(): void
    {
        $this->actingAsRegionalPartner();
        DB::table('team_plan')->insert([['plan' => 11, 'team' => 21], ['plan' => 12, 'team' => 22]]);

        $this->putJson('/api/rooms/assign-teams', ['event' => 1, 'team_ids' => [21], 'room_id' => 32])->assertUnprocessable();
        $this->putJson('/api/rooms/assign-teams', ['event' => 1, 'team_ids' => [22], 'room_id' => 31])->assertUnprocessable();
        $this->putJson('/api/rooms/assign-teams', ['event' => 1, 'team_id' => 22, 'room_id' => 31])->assertUnprocessable();
        $this->putJson('/api/rooms/assign-teams', ['event' => [1], 'team_id' => 21, 'room_id' => 31])->assertForbidden();

        $block = fn (int $id, int $room) => $this->putJson('/api/rooms/assign-types', ['event' => 1, 'type_id' => $id, 'room_id' => $room, 'extra_block' => true]);
        $block(41, 32)->assertUnprocessable();
        $block(42, 31)->assertNotFound();
        $block(41, 31)->assertOk();
        $this->putJson('/api/rooms/assign-types', ['type_id' => 41, 'room_id' => 31, 'extra_block' => true])->assertForbidden();

        $this->assertSame([41 => '31', 42 => null], DB::table('extra_block')->orderBy('id')->pluck('room', 'id')->all());
        $this->assertSame(0, DB::table('team_plan')->whereNotNull('room')->count());
    }

    public function test_free_blocks_stay_in_their_plan_and_take_rooms_of_the_event_only(): void
    {
        $this->actingAsRegionalPartner();
        $save = fn (array $data) => $this->postJson('/api/plans/11/extra-blocks', $data + ['name' => 'Neu']);

        $save(['id' => 42])->assertNotFound();
        $save(['id' => 41, 'room' => 32])->assertUnprocessable();
        $save(['room' => 32])->assertUnprocessable();
        $this->postJson('/api/plans/12/extra-blocks', ['name' => 'Neu'])->assertForbidden();
        $this->deleteJson('/api/extra-blocks/42')->assertForbidden();

        $this->assertSame([41 => 'Eigenes', 42 => 'Fremd'], DB::table('extra_block')->orderBy('id')->pluck('name', 'id')->all());
    }

    public function test_admin_functions_are_closed_to_event_accounts(): void
    {
        $routes = $this->guardedRoutes('flow.admin');
        $this->assertGreaterThan(10, count($routes));
        $this->stubControllers($routes);

        foreach ($routes as [$route]) {
            // The write lock for main tables depends on the environment, not on the account.
            $route->withoutMiddleware('main-tables.writable');

            $this->actingAsRegionalPartner();
            $this->assertSame(403, $this->statusOf($route, 'event', 'event', self::OWN), $this->label($route));

            $this->actingAsEventUser([], admin: true);
            $this->assertSame(200, $this->statusOf($route, 'event', 'event', self::OWN), 'admin: '.$this->label($route));
        }
    }

    /** @return list<array{0: RoutingRoute, 1: list<string>}> route and middleware arguments */
    private function guardedRoutes(string $middleware): array
    {
        $found = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $entry) {
                if (! is_string($entry)) {
                    continue;
                }
                [$alias, $arguments] = array_pad(explode(':', $entry, 2), 2, '');
                if ($alias === $middleware) {
                    $found[] = [$route, $arguments === '' ? [] : explode(',', $arguments)];
                }
            }
        }

        return $found;
    }

    /** Only the middleware counts here; the controllers have their own tests. */
    private function stubControllers(array $routes): void
    {
        foreach ($routes as [$route]) {
            $route->setAction(['uses' => fn () => response('ok')] + $route->getAction());
        }
    }

    private function statusOf(RoutingRoute $route, string $source, string $name, array $ids): int
    {
        $url = preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => match (true) {
            $source !== 'input' && $m[1] === $name => (string) $ids[$source],
            $m[1] === 'event' || $m[1] === 'eventId' => (string) $ids['event'],
            $m[1] === 'subjectType' => 'team',
            default => '1',
        }, $route->uri());

        return $this->json($route->methods()[0], '/'.$url, $source === 'input' ? [$name => $ids['input']] : [])->status();
    }

    private function label(RoutingRoute $route): string
    {
        return $route->methods()[0].' '.$route->uri();
    }

    private function actingAsRegionalPartner(): void
    {
        $this->actingAs(User::query()->findOrFail(7));
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();
        $tables = [
            'user' => ['subject'],
            'user_regional_partner' => ['user', 'regional_partner', 'source', 'can_flow'],
            'event_user_access' => ['user', 'event', 'can_flow'],
            'event' => ['name', 'regional_partner', 'season', 'collect_meal'],
            'event_program' => ['event', 'first_program', 'draht_id'],
            'plan' => ['event'],
            'team' => ['event', 'first_program', 'name'],
            'room' => ['event', 'name'],
            'extra_block' => ['plan', 'room', 'name'],
            'team_plan' => ['plan', 'team', 'team_number_plan', 'room', 'noshow'],
            'event_team_field' => ['event', 'sequence'],
            'event_team_field_value' => ['event_team_field', 'team', 'value'],
            'm_first_program' => ['name', 'sequence'],
        ];
        foreach (['user_regional_partner', 'event_user_access'] as $grants) {
            foreach (['can_scor', 'can_scor_referee', 'can_scor_jury', 'can_scor_admin', 'can_scor_head_referee', 'can_scor_head_judge'] as $column) {
                $tables[$grants][] = $column;
            }
        }
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }

        DB::table('user')->insert([['id' => 7, 'subject' => 'rp'], ['id' => 8, 'subject' => 'invited']]);
        DB::table('user_regional_partner')->insert(['user' => 7, 'regional_partner' => 61, 'source' => 'draht', 'can_flow' => 1]);
        DB::table('m_first_program')->insert(['id' => 3, 'name' => 'CHALLENGE', 'sequence' => 1]);
        foreach ([1 => ['Eigenes', 61], 2 => ['Fremd', 62]] as $n => [$label, $partner]) {
            DB::table('event')->insert(['id' => $n, 'name' => $label, 'regional_partner' => $partner]);
            DB::table('event_program')->insert(['event' => $n, 'first_program' => 3, 'draht_id' => 50 + $n]);
            DB::table('plan')->insert(['id' => 10 + $n, 'event' => $n]);
            DB::table('team')->insert(['id' => 20 + $n, 'event' => $n, 'first_program' => 3, 'name' => $label]);
            DB::table('room')->insert(['id' => 30 + $n, 'event' => $n, 'name' => $label]);
            DB::table('extra_block')->insert(['id' => 40 + $n, 'plan' => 10 + $n, 'name' => $label]);
        }
    }
}
