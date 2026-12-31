<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Print\OverviewSheetPdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SignsKeycloakTokens;
use Tests\TestCase;

/**
 * The online schedule leaves the server only once it is published, or for accounts of the event.
 * Event 1 has plan 11, event 2 has plan 12; nothing is published at first.
 */
class PublicScheduleAccessTest extends TestCase
{
    use SignsKeycloakTokens;

    /** Every public route with a plan or schedule, and whether the PDF service may use it. */
    private const ROUTES = [
        'api/plans/action-now/{planId}' => false,
        'api/plans/action-next/{planId}' => false,
        'api/plans/action-upcoming/{planId}' => false,
        'api/plans/{planId}/visitor/roles' => true,
        'api/plans/{planId}/visitor/schedule' => true,
        'api/plans/{planId}/visitor/lane-meetings' => false,
        'api/plans/{planId}/visitor/table-matches' => false,
        'api/plans/{planId}/visitor/open-volunteer-places' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->createSchema();
        // Only the guard counts here; the controllers have their own tests.
        foreach ($this->planRoutes() as $route) {
            if (! isset(self::ROUTES[$route->uri()])) {
                continue;
            }
            $route->setAction(['uses' => fn () => response()->json(['data' => 'Zeitplan'])] + $route->getAction());
        }
    }

    public function test_every_public_plan_route_is_guarded(): void
    {
        $open = array_filter($this->planRoutes(), fn (RoutingRoute $route) => ! collect($route->gatherMiddleware())
            ->contains(fn ($name) => is_string($name) && str_starts_with($name, 'schedule.published:')));

        $this->assertSame([], array_map(fn (RoutingRoute $route) => $route->uri(), array_values($open)));
        $uris = array_map(fn (RoutingRoute $route) => $route->uri(), $this->planRoutes());
        $this->assertSame([], array_diff(array_keys(self::ROUTES), $uris));
    }

    public function test_guests_get_the_schedule_only_when_it_is_published(): void
    {
        $this->assertClosed();
        foreach ([1, 2, 3] as $level) {
            $this->publish(1, $level);
            $this->assertClosed();
        }

        $this->publish(1, 4);
        $this->assertOpen();
        // Another event does not open with it.
        $this->getJson('/api/plans/12/visitor/roles')->assertForbidden();

        $this->publish(1, 3);
        $this->assertClosed();
    }

    public function test_accounts_of_the_event_get_it_before(): void
    {
        $this->assertOpen($this->bearerFor('rp'));
        $this->assertOpen($this->bearerFor('invited'));
        $this->assertOpen($this->bearerFor('admin', ['flow_admin']));
    }

    public function test_foreign_or_invalid_logins_count_as_guests(): void
    {
        $this->assertClosed($this->bearerFor('foreign'));
        $this->assertClosed($this->bearerFor('unknown'));
        $this->assertClosed($this->bearerFor('rp', [], ['exp' => time() - 60]));
        $this->assertClosed($this->bearerFor('admin', ['flow_admin'], ['aud' => ['other']]));
        $this->assertClosed($this->bearerFor('admin', ['flow_admin'], ['iss' => 'https://example.org']));
        $this->assertClosed(['Authorization' => 'Bearer nonsense']);
        $this->assertSame(3, DB::table('user')->count(), 'public routes create no accounts');

        $this->publish(1, 4);
        $this->assertOpen(['Authorization' => 'Bearer nonsense']);
    }

    public function test_unknown_plans_are_not_found(): void
    {
        foreach (['99', '0', '11abc', '11.0'] as $id) {
            $this->getJson("/api/plans/$id/visitor/roles", $this->bearerFor('admin', ['flow_admin']))->assertNotFound();
        }
    }

    public function test_a_print_job_opens_what_the_print_needs_for_its_plan_until_it_expires(): void
    {
        app(OverviewSheetPdf::class)->remember('job-1', ['plan_id' => 11]);

        foreach (self::ROUTES as $uri => $printable) {
            $this->getJson($this->url($uri).'?print=job-1')->assertStatus($printable ? 200 : 403);
            $this->getJson($this->url($uri, 12).'?print=job-1')->assertForbidden();
            foreach (['print=job-2', 'print=', 'print[]=job-1'] as $query) {
                $this->getJson($this->url($uri).'?'.$query)->assertForbidden();
            }
        }

        $this->travel(OverviewSheetPdf::TTL_MINUTES + 1)->minutes();
        $this->getJson('/api/plans/11/visitor/roles?print=job-1')->assertForbidden();
    }

    public function test_the_public_plan_lookup_follows_the_level_and_never_creates_a_plan(): void
    {
        DB::table('event')->insert(['id' => 3, 'name' => 'C', 'regional_partner' => 61]);
        $rp = $this->bearerFor('rp');

        $this->getJson('/api/plans/public/1')->assertForbidden()->assertJsonPath('code', 'not_published');
        $this->getJson('/api/plans/public/2', $rp)->assertForbidden();
        $plan = ['id' => 11, 'existing' => false, 'last_change' => null, 'locked' => false];
        $this->getJson('/api/plans/public/1', $rp)->assertOk()->assertExactJson($plan);

        $this->publish(1, 4);
        $this->publish(3, 4);
        DB::table('activity_group')->insert(['plan' => 11]);
        $this->getJson('/api/plans/public/1')->assertOk()->assertExactJson(['existing' => true] + $plan);

        // No plan: not found, also for the organiser and for an event that does not exist.
        $this->getJson('/api/plans/public/3')->assertNotFound();
        $this->getJson('/api/plans/public/3', $rp)->assertNotFound();
        $this->getJson('/api/plans/public/99', $this->bearerFor('admin', ['flow_admin']))->assertNotFound();
        $this->assertSame([11, 12], DB::table('plan')->orderBy('id')->pluck('id')->all());
    }

    public function test_the_preview_level_counts_for_accounts_of_the_event_only(): void
    {
        $this->mock(DrahtController::class)->shouldReceive('show')->andReturn(response()->json([]));
        $level = fn (array $headers) => $this->getJson('/api/publish/public-information/1?level=2', $headers)->assertOk()->json('level');

        $this->assertSame(1, $level([]));
        $this->assertSame(1, $level($this->bearerFor('foreign')));
        $this->assertSame(2, $level($this->bearerFor('rp')));
        $this->assertSame(2, $level($this->bearerFor('admin', ['flow_admin'])));
    }

    private function assertOpen(array $headers = []): void
    {
        foreach (array_keys(self::ROUTES) as $uri) {
            $this->assertSame(200, $this->getJson($this->url($uri), $headers)->status(), $uri);
        }
    }

    private function assertClosed(array $headers = []): void
    {
        foreach (array_keys(self::ROUTES) as $uri) {
            $response = $this->getJson($this->url($uri), $headers);
            $this->assertSame(403, $response->status(), $uri);
            $response->assertExactJson(['error' => 'Der Online-Zeitplan ist noch nicht veröffentlicht.', 'code' => 'not_published']);
        }
    }

    private function url(string $uri, int $plan = 11): string
    {
        return '/'.str_replace('{planId}', (string) $plan, $uri);
    }

    private function publish(int $event, int $level): void
    {
        DB::table('publication')->insert(['event' => $event, 'level' => $level, 'last_change' => '2026-12-01 10:00:00']);
    }

    /** @return list<RoutingRoute> all routes below plans/ that need no login */
    private function planRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/plans/')
                && ! in_array('keycloak', $route->gatherMiddleware(), true),
        ));
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();
        foreach ([
            'user' => ['subject'],
            'user_regional_partner' => ['user', 'regional_partner', 'source', 'can_flow'],
            'event_user_access' => ['user', 'event', 'can_flow'],
            'event' => ['name', 'regional_partner', 'date', 'days', 'enddate', 'public_helper_search', 'public_volunteer_data_entry', 'public_team_data_entry'],
            'event_program' => ['event', 'first_program', 'draht_id'],
            'm_first_program' => ['name', 'display_name', 'sequence', 'color_hex'],
            'plan' => ['event', 'name', 'created', 'last_change', 'locked'],
            'activity_group' => ['plan'],
            'publication' => ['event', 'level', 'last_change'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }

        DB::table('user')->insert([['id' => 7, 'subject' => 'rp'], ['id' => 8, 'subject' => 'invited'], ['id' => 9, 'subject' => 'foreign']]);
        DB::table('user_regional_partner')->insert([
            ['user' => 7, 'regional_partner' => 61, 'source' => 'draht', 'can_flow' => 1],
            ['user' => 9, 'regional_partner' => 62, 'source' => 'draht', 'can_flow' => 1],
        ]);
        DB::table('event_user_access')->insert(['user' => 8, 'event' => 1, 'can_flow' => 1]);
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'A', 'regional_partner' => 61, 'date' => '2027-01-30', 'days' => 1],
            ['id' => 2, 'name' => 'B', 'regional_partner' => 62, 'date' => '2027-01-30', 'days' => 1],
        ]);
        DB::table('plan')->insert([['id' => 11, 'event' => 1], ['id' => 12, 'event' => 2]]);
    }
}
