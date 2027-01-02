<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesGeocodedPlaces;
use Tests\TestCase;

/**
 * /geocode is public, but only pages of our own apps may use it.
 */
class GeocodeOwnAppsTest extends TestCase
{
    use CreatesGeocodedPlaces;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->createGeocodedPlaces();
        config([
            'services.nominatim.min_interval' => 0,
            'services.own_apps.domains' => ['hands-on-technology.org', 'handson.tools'],
        ]);
        Http::fake(fn () => Http::response([[
            'lat' => '54.33',
            'lon' => '10.18',
            'display_name' => 'Sokratesplatz, Kiel, 24149, Deutschland',
        ]]));
    }

    private function geocode(array $headers)
    {
        return $this->withHeaders($headers)->getJson('/api/geocode?'.http_build_query([
            'address' => "Sokratesplatz 3\n24149 Kiel",
            'country' => 'de',
        ]));
    }

    public function test_our_apps_may_call_it(): void
    {
        foreach ([
            ['Origin' => 'https://join.hands-on-technology.org'],
            ['Origin' => 'https://test.hero.hands-on-technology.org'],
            ['Origin' => 'https://handson.tools'],
            ['Origin' => 'http://localhost:5173'],
            ['Origin' => 'http://192.168.178.20:5174'],
            ['Referer' => 'https://flow.hands-on-technology.org/event/12'],
            ['Sec-Fetch-Site' => 'same-origin'],
        ] as $headers) {
            $this->geocode($headers)->assertOk()->assertJsonPath('precision', 'street');
        }
    }

    public function test_other_websites_are_turned_away(): void
    {
        foreach ([
            ['Origin' => 'https://example.com'],
            ['Origin' => 'https://hands-on-technology.org.example.com'],
            ['Origin' => 'https://evilhands-on-technology.org'],
            ['Referer' => 'https://example.com/map'],
            ['Sec-Fetch-Site' => 'cross-site'],
            [],
        ] as $headers) {
            $this->geocode($headers)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_cities_take_the_place_near_the_event(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => Http::response([
            ['lat' => '49.78', 'lon' => '9.68', 'display_name' => 'Würzburg', 'addresstype' => 'village', 'importance' => 0.45],
            ['lat' => '47.88', 'lon' => '11.70', 'display_name' => 'Miesbach', 'addresstype' => 'town', 'importance' => 0.44],
        ]));
        $ask = fn (array $near) => $this->withHeaders(['Origin' => 'https://handson.tools'])
            ->postJson('/api/geocode-cities', ['cities' => ['Holzkirchen'], 'near' => $near, 'country' => 'de']);

        $ask(['lat' => 48.14, 'lon' => 11.58])->assertOk()
            ->assertJsonPath('cities.Holzkirchen.lat', 47.88)
            ->assertJsonPath('missing', []);
        $ask(['lat' => 48.14])->assertUnprocessable();
    }

    public function test_towns_are_missing_and_not_unknown_while_the_map_service_gives_no_answer(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => Http::response('', 429));

        $this->withHeaders(['Origin' => 'https://handson.tools'])
            ->postJson('/api/geocode-cities', ['cities' => ['Kiel', '04109']])->assertOk()
            ->assertExactJson(['cities' => [], 'missing' => ['Kiel', '04109']]);
        Http::assertSentCount(1);
    }
}
