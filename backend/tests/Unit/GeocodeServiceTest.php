<?php

namespace Tests\Unit;

use App\Exceptions\PlaceNotSearchedException;
use App\Services\GeocodeService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesGeocodedPlaces;
use Tests\TestCase;

class GeocodeServiceTest extends TestCase
{
    use CreatesGeocodedPlaces;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->createGeocodedPlaces();
        config(['services.nominatim.min_interval' => 0]);
    }

    private function hit(): array
    {
        return [['lat' => '51.34', 'lon' => '12.37', 'display_name' => 'Leipzig', 'addresstype' => 'city', 'importance' => 0.7]];
    }

    public function test_address_uses_the_german_postal_code_and_skips_the_venue_name(): void
    {
        $queries = [];
        Http::fake(function (Request $request) use (&$queries) {
            $data = $request->data();
            $queries[] = $data;

            $matched = ($data['postalcode'] ?? '') === '04356'
                && ($data['street'] ?? '') === 'Messeallee 1'
                && ($data['countrycodes'] ?? '') === 'de';

            return Http::response($matched ? [[
                'lat' => '51.39',
                'lon' => '12.40',
                'display_name' => 'Messeallee 1, Leipzig, Sachsen, 04356, Deutschland',
            ]] : []);
        });

        $result = app(GeocodeService::class)->address("Leipziger Messe, Halle 5\nMesseallee 1\n04356 Leipzig");

        $this->assertNotNull($result);
        $this->assertSame('Messeallee 1, 04356', $result['query']);
        $this->assertSame('street', $result['precision']);
        $this->assertSame('de', $queries[0]['countrycodes'] ?? null);
        $this->assertArrayNotHasKey('q', $queries[0]);
    }

    public function test_address_prefers_the_street_over_a_building_line(): void
    {
        $streets = [];
        Http::fake(function (Request $request) use (&$streets) {
            $data = $request->data();
            if (isset($data['street'])) {
                $streets[] = $data['street'];
            }
            if (($data['street'] ?? '') === 'Sokratesplatz 3' && ($data['postalcode'] ?? '') === '24149') {
                return Http::response([[
                    'lat' => '54.3336122',
                    'lon' => '10.1815225',
                    'display_name' => 'Audimax - HAW Kiel (C18), 3, Sokratesplatz, Kiel, Schleswig-Holstein, 24149, Deutschland',
                ]]);
            }

            return Http::response([]);
        });

        $address = "HAW Kiel - University of Applied Sciences\nSokratesplatz 3\nGebäude C-18\n24149 Kiel";
        $result = app(GeocodeService::class)->address($address, 'de');

        $this->assertNotNull($result);
        $this->assertSame(54.3336122, $result['lat']);
        $this->assertSame(['Sokratesplatz 3'], $streets);
    }

    public function test_address_skips_a_hit_with_another_postal_code(): void
    {
        Http::fake(function (Request $request) {
            $data = $request->data();
            if (isset($data['street'])) {
                // Nominatim's answer for "Gebäude C-18" in 24149: a building in Elsfleth.
                return Http::response([[
                    'lat' => '53.2423634',
                    'lon' => '8.4663539',
                    'display_name' => 'Zugang zur Hochschule Gebäude Weserstraße, Elsfleth, Niedersachsen, 26931, Deutschland',
                ]]);
            }
            if (($data['postalcode'] ?? '') === '24149') {
                return Http::response([[
                    'lat' => '54.3336785',
                    'lon' => '10.1921470',
                    'display_name' => '24149, Neumühlen-Dietrichsdorf, Kiel, Schleswig-Holstein, Deutschland',
                ]]);
            }

            return Http::response([]);
        });

        $result = app(GeocodeService::class)->address("HAW Kiel\nGebäude C-18\n24149 Kiel", 'de');

        $this->assertNotNull($result);
        $this->assertSame(54.3336785, $result['lat']);
        $this->assertSame('postal', $result['precision']);
    }

    public function test_address_falls_back_to_the_bare_city(): void
    {
        Http::fake(function (Request $request) {
            $data = $request->data();

            return Http::response(
                ($data['city'] ?? '') === 'Leipzig' && ($data['countrycodes'] ?? '') === 'de'
                    ? $this->hit()
                    : []
            );
        });

        $result = app(GeocodeService::class)->address("Irgendein Haus\nUnbekannte Straße 9\n04356 Leipzig");

        $this->assertNotNull($result);
        $this->assertSame('Leipzig', $result['query']);
    }

    public function test_swiss_postal_code_stays_in_switzerland(): void
    {
        Http::fake(function (Request $request) {
            $data = $request->data();
            if (($data['countrycodes'] ?? '') === 'de') {
                return Http::response([[
                    'lat' => '51.1119449',
                    'lon' => '6.3949392',
                    'display_name' => 'Chur, Am Tömp, Mönchengladbach, Deutschland',
                ]]);
            }
            if (($data['postalcode'] ?? '') === '7000' && ($data['countrycodes'] ?? '') === 'ch') {
                return Http::response([[
                    'lat' => '46.8565943',
                    'lon' => '9.5286710',
                    'display_name' => '7000, Chur, Graubünden, Schweiz',
                ]]);
            }

            return Http::response([]);
        });

        $address = "Pädagogische Hochschule Graubünden\nScalärastraße 17\n7000 Chur";
        $result = app(GeocodeService::class)->address($address, 'CH');

        $this->assertNotNull($result);
        $this->assertSame(46.8565943, $result['lat']);
        $this->assertSame(9.528671, $result['lon']);
    }

    public function test_four_digit_code_without_country_does_not_search_germany(): void
    {
        $countries = [];
        Http::fake(function (Request $request) use (&$countries) {
            $data = $request->data();
            $countries[] = $data['countrycodes'] ?? '';
            if (($data['postalcode'] ?? '') === '7000' && ($data['countrycodes'] ?? '') === 'ch') {
                return Http::response([[
                    'lat' => '46.85',
                    'lon' => '9.53',
                    'display_name' => '7000, Chur, Schweiz',
                ]]);
            }
            if (($data['countrycodes'] ?? '') === 'at') {
                return Http::response([[
                    'lat' => '47.85',
                    'lon' => '16.52',
                    'display_name' => '7000, Eisenstadt, Österreich',
                ]]);
            }

            return Http::response([]);
        });

        $result = app(GeocodeService::class)->address("Scalärastraße 17\n7000 Chur");

        $this->assertNotNull($result);
        $this->assertSame(46.85, $result['lat']);
        $this->assertNotContains('de', $countries);
    }

    public function test_city_uses_free_text_so_villages_resolve(): void
    {
        Http::fake(function (Request $request) {
            return Http::response(($request->data()['q'] ?? '') === 'Machern' ? $this->hit() : []);
        });

        $result = app(GeocodeService::class)->city('Machern');

        $this->assertNotNull($result);
        $this->assertSame(51.34, $result['lat']);
    }

    public function test_city_strips_district_and_parenthesis_suffixes(): void
    {
        Http::fake(function (Request $request) {
            return Http::response(($request->data()['q'] ?? '') === 'Leipzig' ? $this->hit() : []);
        });

        $this->assertNotNull(app(GeocodeService::class)->city('Leipzig OT Liebertwolkwitz'));
        $this->assertNotNull(app(GeocodeService::class)->city('Leipzig (Sachsen)'));
        $this->assertNotNull(app(GeocodeService::class)->city('Leipzig Nord'));
        $this->assertNotNull(app(GeocodeService::class)->city('Leipzig Lindenau'));
    }

    /** The name, null if there is no such place, false while nobody knows. */
    private function cityOrWaiting(string $city, bool $cacheOnly = false): string|false|null
    {
        try {
            return app(GeocodeService::class)->city($city, cacheOnly: $cacheOnly)['display_name'] ?? null;
        } catch (PlaceNotSearchedException) {
            return false;
        }
    }

    public function test_hits_stay_when_the_cache_is_emptied(): void
    {
        Http::fake(fn () => Http::response($this->hit()));

        app(GeocodeService::class)->city('Leipzig');
        Cache::flush();
        $this->travel(2)->years();
        $this->assertSame('Leipzig', $this->cityOrWaiting('Leipzig'));
        $this->assertSame('Leipzig', $this->cityOrWaiting('LEIPZIG', cacheOnly: true));

        Http::assertSentCount(1);
    }

    public function test_misses_are_cached_so_they_do_not_burn_the_rate_limit(): void
    {
        Http::fake(fn () => Http::response([]));

        $this->assertNull($this->cityOrWaiting('Nirgendwo'));
        $this->assertNull($this->cityOrWaiting('Nirgendwo'));

        Http::assertSentCount(1);
    }

    public function test_cache_only_lookup_does_not_call_nominatim(): void
    {
        Http::fake(fn () => Http::response($this->hit()));

        $this->assertFalse($this->cityOrWaiting('Leipzig', cacheOnly: true));
        Http::assertNothingSent();

        app(GeocodeService::class)->city('Leipzig');
        $this->assertNotNull(app(GeocodeService::class)->city('Leipzig', cacheOnly: true));
    }

    private function place(string $name, float $lat, float $lon, string $kind, float $importance, string $country): array
    {
        return [
            'lat' => (string) $lat, 'lon' => (string) $lon, 'display_name' => $name, 'addresstype' => $kind,
            'importance' => $importance, 'address' => ['country_code' => $country],
        ];
    }

    private const MUNICH = ['lat' => 48.14, 'lon' => 11.58];

    public function test_of_two_places_with_the_same_name_the_one_near_the_event_wins(): void
    {
        Http::fake(fn () => Http::response([
            $this->place('Holzkirchen, Landkreis Würzburg', 49.78, 9.68, 'village', 0.45, 'de'),
            $this->place('Holzkirchen, Landkreis Miesbach', 47.88, 11.70, 'town', 0.44, 'de'),
            $this->place('Holzkirchen, Alling', 48.14, 11.31, 'hamlet', 0.20, 'de'),
        ]));

        $service = app(GeocodeService::class);

        $this->assertSame('Holzkirchen, Landkreis Miesbach', $service->city('Holzkirchen', self::MUNICH, 'de')['display_name']);
        $this->assertSame('Holzkirchen, Landkreis Würzburg', $service->city('Holzkirchen')['display_name']);
        Http::assertSentCount(1);
    }

    public function test_a_big_city_far_away_beats_a_hamlet_next_door(): void
    {
        Http::fake(fn () => Http::response([
            $this->place('Köln', 50.94, 6.96, 'city', 0.76, 'de'),
            $this->place('Köln, Weiler', 48.2, 11.6, 'hamlet', 0.15, 'de'),
        ]));

        $this->assertSame('Köln', app(GeocodeService::class)->city('Köln', self::MUNICH, 'de')['display_name']);
    }

    public function test_the_country_of_the_event_decides_between_two_close_places(): void
    {
        Http::fake(fn () => Http::response([
            $this->place('Bulle, Doubs', 46.89, 6.22, 'city', 0.56, 'fr'),
            $this->place('Bulle, Fribourg', 46.62, 7.06, 'town', 0.48, 'ch'),
        ]));

        $this->assertSame('Bulle, Fribourg', app(GeocodeService::class)->city('Bulle', ['lat' => 46.52, 'lon' => 6.63], 'CH')['display_name']);
    }

    public function test_places_outside_germany_are_searched_and_a_stop_is_not_a_place(): void
    {
        config(['services.nominatim.countrycodes' => 'de']);
        Http::fake(fn (Request $request) => Http::response(str_contains($request->data()['countrycodes'], 'ch') ? [
            $this->place('Chur, Mönchengladbach', 51.11, 6.40, 'highway', 0.9, 'de'),
            $this->place('Chur, Graubünden', 46.85, 9.53, 'town', 0.59, 'ch'),
        ] : []));

        $this->assertSame('Chur, Graubünden', app(GeocodeService::class)->city('Chur')['display_name']);
    }

    public function test_an_independent_town_is_listed_as_a_county(): void
    {
        Http::fake(fn () => Http::response([
            $this->place('Landkreis Aschaffenburg, Bayern', 50.0, 9.3, 'county', 0.7, 'de'),
            $this->place('Aschaffenburg, Bayern', 49.97, 9.14, 'county', 0.6, 'de'),
        ]));

        $this->assertSame('Aschaffenburg, Bayern', app(GeocodeService::class)->city('Aschaffenburg')['display_name']);
    }

    public function test_something_that_is_no_settlement_counts_only_near_the_event(): void
    {
        Http::fake(fn () => Http::response([$this->place('Zugerberg', 47.14, 8.54, 'peak', 0.3, 'ch')]));

        $this->assertNotNull(app(GeocodeService::class)->city('Zugerberg', ['lat' => 47.48, 'lon' => 8.22]));
        $this->assertNull(app(GeocodeService::class)->city('Zugerberg', self::MUNICH));
        $this->assertNull(app(GeocodeService::class)->city('Zugerberg'));
    }

    public function test_after_a_useless_answer_nobody_asks_for_some_minutes(): void
    {
        $down = true;
        Http::fake(function () use (&$down) {
            return $down ? Http::response('', 503) : Http::response([
                ['addresstype' => 'city', 'importance' => 0.7, 'lat' => '51.34', 'lon' => '12.37', 'display_name' => 'Leipzig, 04109'],
            ]);
        });

        $this->assertFalse($this->cityOrWaiting('Leipzig'));
        $down = false;
        $this->assertFalse($this->cityOrWaiting('Halle'));
        $this->assertNull(app(GeocodeService::class)->address('04109 Leipzig'));
        $this->assertNotNull(app(GeocodeService::class)->pausedUntil());
        Http::assertSentCount(1);

        $this->travel(6)->minutes();
        $this->assertNull(app(GeocodeService::class)->pausedUntil());
        $this->assertSame('Leipzig, 04109', $this->cityOrWaiting('Leipzig'));
        $this->assertNotNull(app(GeocodeService::class)->address('04109 Leipzig'));
    }

    public function test_the_service_may_ask_for_a_longer_pause(): void
    {
        Http::fake(fn () => Http::response('', 429, ['Retry-After' => '1200']));

        $this->cityOrWaiting('Leipzig');

        $this->assertEqualsWithDelta(1200, now()->diffInSeconds(app(GeocodeService::class)->pausedUntil()), 2);
    }

    public function test_a_name_the_service_cannot_read_does_not_hold_up_the_others(): void
    {
        Http::fake(fn (Request $request) => $request['q'] === '%' ? Http::response('Bad', 400) : Http::response($this->hit()));

        $this->assertNull($this->cityOrWaiting('%'));
        $this->assertSame('Leipzig', $this->cityOrWaiting('Leipzig'));
    }

    public function test_nobody_asks_while_somebody_else_does(): void
    {
        Http::fake(fn () => Http::response($this->hit()));
        $lock = Cache::lock('geocode:turn', 30);
        $lock->get();

        $this->assertFalse($this->cityOrWaiting('Leipzig'));
        Http::assertNothingSent();

        $lock->release();
        $this->assertSame('Leipzig', $this->cityOrWaiting('Leipzig'));
    }

    public function test_a_place_found_by_somebody_else_in_the_meantime_is_not_searched_again(): void
    {
        Http::fake(fn () => Http::response($this->hit()));
        $waiting = app(GeocodeService::class);
        $waiting->remember(['Leipzig']);

        app(GeocodeService::class)->city('Leipzig');

        $this->assertNotNull($waiting->city('Leipzig'));
        Http::assertSentCount(1);
    }

    public function test_a_place_that_was_not_found_is_searched_again_later(): void
    {
        $hits = [];
        Http::fake(function () use (&$hits) {
            return Http::response($hits);
        });

        $this->assertNull($this->cityOrWaiting('Leipzig'));
        $hits = $this->hit();
        $this->travel(7)->hours();
        $this->assertNull($this->cityOrWaiting('Leipzig', cacheOnly: true));
        $this->assertSame('Leipzig', $this->cityOrWaiting('Leipzig'));
    }

    public function test_places_from_the_cache_of_before_move_to_the_table(): void
    {
        Http::fake();
        Cache::put('geocode:places:'.sha1('de,at,ch,li,fr:leipzig'), [
            ['lat' => 51.34, 'lon' => 12.37, 'display_name' => 'Leipzig', 'kind' => 'city', 'importance' => 0.7, 'country' => 'de'],
        ], now()->addDays(30));

        $this->assertSame('Leipzig', $this->cityOrWaiting('Leipzig'));

        $this->assertSame(1, DB::table('geocoded_place')->where('name', 'Leipzig')->count());
        Http::assertNothingSent();
    }

    public function test_the_last_useless_answers_are_kept_without_the_searched_place(): void
    {
        $answers = [
            Http::response('<p>Access blocked: Leipzig, /search?q=Leipzig</p>', 403, ['Retry-After' => '60', 'Server' => 'nginx']),
            Http::failedConnection('cURL error 28: Timeout for https://example.org/search?street=Messeallee+1&postalcode=04356'),
            Http::response('<html>Wartung</html>'),
        ];
        Http::fake(function () use (&$answers) {
            return ($next = array_shift($answers)) instanceof \Closure ? $next(...func_get_args()) : $next ?? Http::response([], 429);
        });
        $ask = function (string $city) {
            Cache::forget('geocode:paused-until');
            $this->assertFalse($this->cityOrWaiting($city));
        };

        $ask('Leipzig');
        $ask('Halle');
        $ask('Dresden');

        [$noJson, $timeout, $blocked] = Cache::get('geocode:failures');
        $this->assertSame([403, '60', 'nginx'], [$blocked['status'], $blocked['retry_after'], $blocked['answered_by']]);
        $this->assertStringContainsString('Access blocked', $blocked['text']);
        $this->assertStringNotContainsString('Leipzig', $blocked['text']);
        $this->assertNull($timeout['status']);
        $this->assertStringContainsString('cURL error 28', $timeout['text']);
        $this->assertStringNotContainsString('Messeallee', $timeout['text']);
        $this->assertSame([200, '<html>Wartung</html>'], [$noJson['status'], $noJson['text']]);

        foreach (range(1, 25) as $number) {
            $ask('Ort'.$number);
        }
        $this->assertCount(20, Cache::get('geocode:failures'));
    }

    public function test_a_place_that_does_not_exist_is_no_useless_answer(): void
    {
        Http::fake(fn () => Http::response([]));

        $this->assertNull(app(GeocodeService::class)->city('Nirgendwo'));

        $this->assertNull(Cache::get('geocode:failures'));
    }
}
