<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Services\SeasonService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesGeocodedPlaces;
use Tests\TestCase;

/** Admin: search the towns of all teams of the season ahead of time. */
class TeamPlacesTest extends TestCase
{
    use CreatesGeocodedPlaces;

    private const URL = '/api/admin/helpers/team-places';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.nominatim.min_interval' => 0]);
        $this->createGeocodedPlaces();
        foreach (['m_season', 'event', 'team'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('m_season', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('year');
        });
        Schema::create('event', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('season');
            $table->string('country')->nullable();
        });
        Schema::create('team', function (Blueprint $table) {
            $table->id();
            $table->integer('event');
            $table->string('location')->nullable();
        });
        DB::table('m_season')->insert([
            ['id' => 1, 'name' => 'Alt', 'year' => SeasonService::currentSeasonYear() - 1],
            ['id' => 2, 'name' => 'BIOGLOW', 'year' => SeasonService::currentSeasonYear()],
        ]);
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'Früher', 'season' => 1, 'country' => null],
            ['id' => 2, 'name' => 'Leipzig', 'season' => 2, 'country' => null],
            ['id' => 3, 'name' => 'Chur', 'season' => 2, 'country' => 'ch'],
        ]);
        foreach ([[1, 'Bremen'], [2, 'Leipzig'], [2, ' leipzig '], [2, 'Tippfeler'], [2, ''], [2, null], [3, 'Leipzig'], [3, 'Chur']] as [$event, $town]) {
            DB::table('team')->insert(['event' => $event, 'location' => $town]);
        }
    }

    private function fakeMapService(): void
    {
        Http::fake(fn (Request $request) => Http::response($request['q'] === 'Tippfeler' ? [] : [
            ['lat' => '1', 'lon' => '2', 'display_name' => $request['q'], 'addresstype' => 'town', 'importance' => 0.5],
        ]));
    }

    public function test_only_admins_may_use_it(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL)->assertUnauthorized();
    }

    public function test_every_town_of_the_season_is_searched_once(): void
    {
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->fakeMapService();

        $this->getJson(self::URL)->assertOk()->assertExactJson([
            'season' => 'BIOGLOW', 'total' => 3, 'found' => 0, 'missing' => 3, 'unknown' => [], 'paused_until' => null,
        ]);
        Http::assertNothingSent();

        $done = [
            'season' => 'BIOGLOW', 'total' => 3, 'found' => 2, 'missing' => 0,
            'unknown' => [['name' => 'Tippfeler', 'events' => ['Leipzig']]], 'paused_until' => null,
        ];
        $this->postJson(self::URL)->assertOk()->assertExactJson($done);
        $this->postJson(self::URL)->assertOk()->assertExactJson($done);
        Http::assertSentCount(3);

        // Days later nothing is missing.
        $this->travel(40)->days();
        $this->getJson(self::URL)->assertOk()->assertExactJson($done);
    }

    public function test_the_search_stops_when_the_map_service_gives_no_answer(): void
    {
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        Http::fake(fn () => Http::response('', 429));

        $this->postJson(self::URL)->assertOk()->assertJsonPath('missing', 3)->assertJsonPath('unknown', [])
            ->assertJson(fn ($json) => $json->whereType('paused_until', 'string')->etc());
        Http::assertSentCount(1);
    }
}
