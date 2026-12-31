<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use App\Services\MainTableSchemaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MainTablesAdminApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readOnlyTiers')]
    public function test_test_and_production_are_read_only(array $config, string $host): void
    {
        config($config);
        $this->actingAsFlow(true);
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('discoverMTables')->andReturn([]);
            $mock->shouldReceive('prepareWritePayload', 'deleteImpact')->never();
        });

        $this->getJson("{$host}/api/admin/main-tables")->assertOk()->assertJsonPath('read_only', true);

        $writes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('main-tables.writable', $route->gatherMiddleware(), true));
        $this->assertCount(25, $writes);
        foreach ($writes as $route) {
            $uri = preg_replace('/\{\w+\}/', '1', $route->uri());
            $this->json($route->methods()[0], "{$host}/{$uri}")
                ->assertForbidden()
                ->assertJson(['error' => 'm-Tabellen lassen sich nur auf Dev ändern.']);
        }
    }

    public function test_writes_outside_the_admin_path_need_an_admin(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('main-tables.writable', $route->gatherMiddleware(), true)
                && ! str_starts_with($route->uri(), 'api/admin'));
        $this->assertCount(8, $routes);

        foreach ([false, null] as $admin) {
            if ($admin === false) {
                $this->actingAsFlow(false);
            } else {
                $this->app['auth']->forgetGuards();
            }
            foreach ($routes as $route) {
                $uri = preg_replace('/\{\w+\}/', '1', $route->uri());
                $this->json($route->methods()[0], "/{$uri}")
                    ->assertForbidden()
                    ->assertJson(['error' => 'Forbidden - admin role required']);
            }
        }
    }

    private function actingAsFlow(bool $admin): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $this->actingAs($user);
    }

    public static function readOnlyTiers(): array
    {
        return [
            'production by environment' => [['app.env' => 'production'], 'http://localhost'],
            'test by app url' => [['app.url' => 'https://test.flow.hands-on-technology.org'], 'http://localhost'],
            'test by request host' => [[], 'https://test.flow.hands-on-technology.org'],
        ];
    }

    public function test_dev_stays_writable(): void
    {
        config(['app.env' => 'local', 'app.url' => 'https://dev.flow.hands-on-technology.org']);
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('discoverMTables')->andReturn([]);
            $mock->shouldReceive('isAllowedTable')->with('m_level')->andReturn(true);
            $mock->shouldReceive('prepareWritePayload')->once()->andReturn(['ok' => false, 'error' => 'reached']);
        });

        $this->getJson('https://dev.flow.hands-on-technology.org/api/admin/main-tables')
            ->assertOk()->assertJsonPath('read_only', false);
        $this->postJson('https://dev.flow.hands-on-technology.org/api/admin/main-tables/m_level', [])
            ->assertStatus(422)->assertJson(['error' => 'reached']);
    }

    public function test_schema_returns_404_for_disallowed_table(): void
    {
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('isAllowedTable')->with('users')->andReturn(false);
        });

        $this->getJson('/api/admin/main-tables/users/schema')
            ->assertNotFound()
            ->assertJson(['error' => 'Table not allowed']);
    }

    public function test_store_rejects_unknown_columns(): void
    {
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('isAllowedTable')->with('m_level')->andReturn(true);
            $mock->shouldReceive('prepareWritePayload')
                ->once()
                ->andReturn(['ok' => false, 'error' => 'Unknown column: hacker']);
        });

        $this->postJson('/api/admin/main-tables/m_level', ['name' => 'X', 'hacker' => 1])
            ->assertStatus(422)
            ->assertJson(['error' => 'Unknown column: hacker']);
    }

    public function test_destroy_returns_409_when_restrict_blockers_exist(): void
    {
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('isAllowedTable')->with('m_level')->andReturn(true);
            $mock->shouldReceive('deleteImpact')
                ->with('m_level', '1')
                ->andReturn([
                    'can_delete' => false,
                    'blockers' => [
                        [
                            'table' => 'm_parameter',
                            'column' => 'level',
                            'count' => 3,
                            'delete_rule' => 'RESTRICT',
                        ],
                    ],
                    'cascade_impact' => [],
                ]);
            $mock->shouldReceive('getPrimaryKeyColumn')->never();
        });

        $this->deleteJson('/api/admin/main-tables/m_level/1')
            ->assertStatus(409)
            ->assertJsonPath('error', 'Delete blocked by foreign key references')
            ->assertJsonPath('blockers.0.table', 'm_parameter');
    }

    public function test_get_count_requires_allowlist(): void
    {
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('isAllowedTable')->with('users')->andReturn(false);
        });

        $this->getJson('/api/admin/main-tables/users/count')
            ->assertNotFound()
            ->assertJson(['error' => 'Table not allowed']);
    }

    public function test_store_allows_m_match_writes(): void
    {
        $this->mock(MainTableSchemaService::class, function ($mock) {
            $mock->shouldReceive('isAllowedTable')->with('m_match')->andReturn(true);
            $mock->shouldReceive('prepareWritePayload')
                ->once()
                ->andReturn(['ok' => true, 'data' => [
                    'first_program' => 3,
                    'teams' => 8,
                    'tables' => 2,
                ]]);
            $mock->shouldReceive('getPrimaryKeyColumn')->with('m_match')->andReturn('id');
        });

        Schema::dropIfExists('m_match');
        Schema::create('m_match', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('first_program')->nullable();
            $table->unsignedInteger('teams')->nullable();
            $table->unsignedInteger('tables')->nullable();
        });

        $this->postJson('/api/admin/main-tables/m_match', [
            'first_program' => 3,
            'teams' => 8,
            'tables' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('data.first_program', 3)
            ->assertJsonPath('data.teams', 8);
    }
}
