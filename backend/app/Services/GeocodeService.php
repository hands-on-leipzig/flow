<?php

namespace App\Services;

use App\Exceptions\PlaceNotSearchedException;
use App\Support\CountryCode;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Nominatim lookups for the two kinds of places FLOW shows on a map:
 * a venue (a full postal address) and a team home town (a place name).
 */
class GeocodeService
{
    private const USER_AGENT = 'FLL Flow Planning Tool (https://github.com/hands-on-leipzig/flow)';

    private const HIT_TTL_DAYS = 30;

    private const MISS_TTL_HOURS = 6;

    /** After an answer that is of no use, nobody asks the service for this long. */
    private const PAUSE_MINUTES = 5;

    private const PAUSED_KEY = 'geocode:paused-until';

    /** One request at a time, whoever asks. A request waits this long for its turn. */
    private const TURN_WAIT_SECONDS = 6;

    /** Longer than any request takes, in case the one whose turn it is never comes back. */
    private const TURN_SECONDS = 30;

    /** The last answers that were of no use, newest first, to find out why without access to the server. */
    private const FAILURES_KEY = 'geocode:failures';

    private const FAILURES_KEPT = 20;

    private const TEAM_COUNTRIES = ['de', 'at', 'ch', 'li', 'fr'];

    /** What Nominatim calls a place where people live. */
    private const SETTLEMENTS = [
        'city', 'town', 'village', 'hamlet', 'municipality', 'borough', 'suburb',
        'quarter', 'neighbourhood', 'city_district', 'isolated_dwelling', 'locality',
    ];

    private const CLOSE_KM = 100;

    /** Rows of geocoded_place by search key, null if there is none. */
    private array $remembered = [];

    /**
     * Resolve a postal address inside one country.
     *
     * DE uses a 5-digit PLZ, AT and CH a 4-digit one. The lookup is the postal
     * code (plus the street when one is present), limited to that country.
     * A free-text search of the venue name is not used: "Chur" inside Germany
     * is a bus stop in Mönchengladbach.
     *
     * Nominatim does not insist on the postal code: for "Gebäude C-18" with
     * 24149 (Kiel) it answers with a building in Elsfleth, 26931. A hit counts
     * only when it carries the postal code that was asked for.
     *
     * `precision` says how close the hit is: street, postal (centre of the
     * postal code), city or text (free-text search).
     *
     * @return array{lat: float, lon: float, display_name: string, query: string, precision: string}|null
     */
    public function address(string $address, ?string $country = null): ?array
    {
        $country = CountryCode::normalize($country) ?? CountryCode::markedInAddress($address);
        $parsed = $this->parsePostalAddress($address, $country);

        foreach ($this->addressAttempts($parsed, $country) as $attempt) {
            $result = $this->lookup('address', $attempt['key'], $attempt['query']);
            if ($result === null) {
                continue;
            }
            if ($attempt['city'] !== null && ! $this->displayContains($result['display_name'], $attempt['city'])) {
                continue;
            }
            if ($attempt['postal'] !== null && ! $this->displayHasPostal($result['display_name'], $attempt['postal'])) {
                continue;
            }

            return $result + ['query' => $attempt['label'], 'precision' => $attempt['precision']];
        }

        return null;
    }

    /** Country of a postal address, or null when only the free-text search finds something. */
    public function countryOf(string $address): ?string
    {
        $hit = $this->address($address);

        return $hit === null || $hit['precision'] === 'text' ? null : CountryCode::named($hit['display_name']);
    }

    /**
     * Resolve the home town of a team. Many names exist several times, so the
     * size of the place counts together with the distance to the event (`near`)
     * and the country of the event. Streets, stations and regions with that name
     * are not places; only something close by, like a mountain, is good enough.
     *
     * @param  array{lat: float, lon: float}|null  $near
     * @return array{lat: float, lon: float, display_name: string, query: string}|null null if there is no such place
     *
     * @throws PlaceNotSearchedException
     */
    public function city(string $city, ?array $near = null, ?string $country = null, bool $cacheOnly = false): ?array
    {
        $country = CountryCode::normalize($country);
        $fallback = null;

        foreach ($this->cityCandidates($city) as $candidate) {
            $hits = $this->places($candidate, $country, $cacheOnly);

            $settlements = array_filter($hits, fn (array $hit) => in_array($hit['kind'], self::SETTLEMENTS, true));
            // Independent towns such as Aschaffenburg are listed as a county; "Landkreis …" has another name.
            $settlements = $settlements ?: array_filter($hits, fn (array $hit) => in_array($hit['kind'], ['county', 'state'], true)
                && mb_strtolower(trim(explode(',', $hit['display_name'])[0])) === mb_strtolower($candidate));
            $best = $this->bestPlace($settlements, $near, $country);
            if ($best !== null) {
                return $best + ['query' => $candidate];
            }

            if ($fallback === null && $near !== null) {
                $close = array_filter($hits, fn (array $hit) => $this->distanceKm($hit, $near) <= self::CLOSE_KM);
                $best = $this->bestPlace($close, $near, $country);
                $fallback = $best === null ? null : $best + ['query' => $candidate];
            }
        }

        return $fallback;
    }

    /**
     * @param  array<array{lat: float, lon: float, display_name: string, kind: string, importance: float, country: ?string}>  $hits
     * @param  array{lat: float, lon: float}|null  $near
     * @return array{lat: float, lon: float, display_name: string}|null
     */
    private function bestPlace(array $hits, ?array $near, ?string $country): ?array
    {
        $best = null;
        $bestScore = -INF;
        foreach ($hits as $hit) {
            // Importance runs from 0 to 1: a village has about 0.4, a city like Köln 0.75.
            $score = $hit['importance'];
            if ($near !== null) {
                $score -= min(0.4, $this->distanceKm($hit, $near) * 0.0015);
            }
            if ($country !== null && $hit['country'] === $country) {
                $score += 0.15;
            }
            if ($score > $bestScore) {
                $best = $hit;
                $bestScore = $score;
            }
        }

        return $best === null ? null : ['lat' => $best['lat'], 'lon' => $best['lon'], 'display_name' => $best['display_name']];
    }

    /**
     * @param  array{lat: float, lon: float}  $a
     * @param  array{lat: float, lon: float}  $b
     */
    private function distanceKm(array $a, array $b): float
    {
        $lat = deg2rad($b['lat'] - $a['lat']);
        $lon = deg2rad($b['lon'] - $a['lon']);
        $h = sin($lat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($lon / 2) ** 2;

        return 12742 * asin(min(1.0, sqrt($h)));
    }

    /**
     * Reads many towns at once, before city() is asked for each of them.
     *
     * @param  iterable<string>  $cities
     */
    public function remember(iterable $cities, ?string $country = null): void
    {
        $names = [];
        foreach ($cities as $city) {
            foreach ($this->cityCandidates($city) as $name) {
                $names[$this->placeKey($name, CountryCode::normalize($country))] = $name;
            }
        }
        $this->readPlaces(array_diff_key($names, array_filter($this->remembered)));
    }

    /** Until when nobody asks the map service, or null. */
    public function pausedUntil(): ?Carbon
    {
        $until = Cache::get(self::PAUSED_KEY);

        return is_numeric($until) && $until > now()->getTimestamp() ? Carbon::createFromTimestamp($until) : null;
    }

    /**
     * Everything with this name in the countries teams come from.
     *
     * @return list<array{lat: float, lon: float, display_name: string, kind: string, importance: float, country: ?string}>
     *
     * @throws PlaceNotSearchedException
     */
    private function places(string $name, ?string $country, bool $cacheOnly): array
    {
        $key = $this->placeKey($name, $country);
        if (! array_key_exists($key, $this->remembered)) {
            $this->readPlaces([$key => $name]);
        }

        $known = $this->knownHits($key, $cacheOnly);
        if ($known === null && ! $cacheOnly) {
            $known = $this->inTurn(function () use ($key, $name, $country) {
                // Somebody else may have found it in the meantime.
                $this->readPlaces([$key => $name]);

                return $this->knownHits($key, false) ?? $this->searchPlaces($key, $name, $country);
            });
        }

        return $known ?? throw new PlaceNotSearchedException($name);
    }

    /** A place that was not found may be added to the map one day, so it is searched again. */
    private function knownHits(string $key, bool $anyAge): ?array
    {
        $row = $this->remembered[$key];
        $old = $row !== null && $row['hits'] === [] && $row['searched_at']->lt(now()->subHours(self::MISS_TTL_HOURS));

        return $row === null || ($old && ! $anyAge) ? null : $row['hits'];
    }

    private function searchPlaces(string $key, string $name, ?string $country): ?array
    {
        $rows = $this->call(['q' => $name, 'countrycodes' => self::teamCountries($country), 'limit' => 20, 'addressdetails' => 1]);
        if ($rows === null) {
            return null;
        }

        return $this->storePlace($key, $name, array_map(fn (array $row) => $this->position($row) + [
            'kind' => (string) ($row['addresstype'] ?? ''),
            'importance' => (float) ($row['importance'] ?? 0),
            'country' => CountryCode::normalize($row['address']['country_code'] ?? null),
        ], $rows));
    }

    private function storePlace(string $key, string $name, array $hits): array
    {
        DB::table('geocoded_place')->upsert([[
            'search_key' => $key,
            'name' => mb_substr($name, 0, 255),
            'hits' => json_encode($hits, JSON_UNESCAPED_UNICODE),
            'searched_at' => now(),
        ]], ['search_key'], ['hits', 'searched_at']);
        $this->remembered[$key] = ['hits' => $hits, 'searched_at' => now()];

        return $hits;
    }

    /** @param  array<string, string>  $names  by search key */
    private function readPlaces(array $names): void
    {
        foreach (array_chunk($names, 500, true) as $chunk) {
            $rows = DB::table('geocoded_place')->whereIn('search_key', array_keys($chunk))->get()->keyBy('search_key');
            foreach ($chunk as $key => $name) {
                $row = $rows->get($key);
                $this->remembered[$key] = $row === null ? null : [
                    'hits' => json_decode($row->hits, true) ?: [],
                    'searched_at' => Carbon::parse($row->searched_at),
                ];
            }

            // What was found before there was the table is still in the cache for some days.
            $missing = array_filter($chunk, fn (string $key) => $this->remembered[$key] === null, ARRAY_FILTER_USE_KEY);
            $cached = $missing ? Cache::many(array_map(fn (string $key) => 'geocode:places:'.$key, array_keys($missing))) : [];
            foreach ($missing as $key => $name) {
                $hits = $cached['geocode:places:'.$key] ?? null;
                if (is_array($hits) && $hits !== []) {
                    $this->storePlace($key, $name, $hits);
                }
            }
        }
    }

    private function placeKey(string $name, ?string $country): string
    {
        return sha1(self::teamCountries($country).':'.mb_strtolower($name));
    }

    /** Where a town is searched. */
    public static function teamCountries(?string $country): string
    {
        $extra = $country !== null && ! in_array($country, self::TEAM_COUNTRIES, true) ? [$country] : [];

        return implode(',', [...self::TEAM_COUNTRIES, ...$extra]);
    }

    /**
     * @param  array{street: string, postal: ?string, city: ?string, lines: list<string>}  $parsed
     * @return list<array{key: string, label: string, city: ?string, postal: ?string, precision: string, query: array<string, string>}>
     */
    private function addressAttempts(array $parsed, ?string $country): array
    {
        $street = $parsed['street'];
        $postal = $parsed['postal'];
        $city = $parsed['city'];
        $attempts = [];

        if ($postal !== null) {
            $countries = $this->postalCountries($country, $postal);
            $mustMatchCity = $country === null && strlen($postal) === 4;
            foreach ($countries as $code) {
                if ($street !== '') {
                    $attempts[] = [
                        'key' => 'street:'.$code.':'.$postal.':'.$street,
                        'label' => $street.', '.$postal,
                        'city' => $mustMatchCity ? $city : null,
                        'postal' => $postal,
                        'precision' => 'street',
                        'query' => [
                            'street' => $street,
                            'postalcode' => $postal,
                            'countrycodes' => $code,
                        ],
                    ];
                }
                $attempts[] = [
                    'key' => 'postal:'.$code.':'.$postal.':'.($mustMatchCity ? (string) $city : ''),
                    'label' => $postal.($city ? ' '.$city : ''),
                    'city' => $mustMatchCity ? $city : null,
                    'postal' => $postal,
                    'precision' => 'postal',
                    'query' => [
                        'postalcode' => $postal,
                        'countrycodes' => $code,
                    ],
                ];
                if ($city !== null && $city !== '') {
                    $attempts[] = [
                        'key' => 'city:'.$code.':'.$postal.':'.$city,
                        'label' => $city,
                        'city' => $mustMatchCity ? $city : null,
                        'postal' => null,
                        'precision' => 'city',
                        'query' => [
                            'city' => $city,
                            'countrycodes' => $code,
                        ],
                    ];
                }
            }

            return $attempts;
        }

        $lines = $parsed['lines'];
        if ($lines === []) {
            return [];
        }
        $code = $country ?? '';
        foreach ($this->looseCandidates($lines) as $candidate) {
            $query = ['q' => $candidate];
            if ($code !== '') {
                $query['countrycodes'] = $code;
            }
            $attempts[] = [
                'key' => 'q:'.$code.':'.$candidate,
                'label' => $candidate,
                'city' => null,
                'postal' => null,
                'precision' => 'text',
                'query' => $query,
            ];
        }

        return $attempts;
    }

    /**
     * Countries whose postal-code length matches. A 4-digit code without a
     * known country is tried in Switzerland and then Austria. Germany is not
     * one of them: its codes have five digits, and a German free-text search
     * of the place name resolves homonyms such as the bus stop Chur.
     *
     * @return list<string>
     */
    private function postalCountries(?string $country, string $postal): array
    {
        if ($country !== null) {
            return [$country];
        }

        return strlen($postal) === 5 ? ['de'] : ['ch', 'at'];
    }

    /**
     * @return array{street: string, postal: ?string, city: ?string, lines: list<string>}
     */
    private function parsePostalAddress(string $address, ?string $country): array
    {
        $lines = $this->splitLines($address);
        $postal = null;
        $city = null;
        $postalIndex = null;

        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $found = $this->postalLine($lines[$i], $country);
            if ($found === null) {
                continue;
            }
            $postal = $found['postal'];
            $city = $found['city'];
            $postalIndex = $i;
            break;
        }

        $street = $this->pickStreet($lines, $postalIndex);

        return [
            'street' => $street,
            'postal' => $postal,
            'city' => $city !== '' ? $city : null,
            'lines' => $lines,
        ];
    }

    /**
     * @return array{postal: string, city: string}|null
     */
    private function postalLine(string $line, ?string $country): ?array
    {
        if (! preg_match('/^(?:(?:CH|AT|A|DE|D)[-\s]*)?(\d{4,5})\b\s*(.*)$/iu', $line, $match)) {
            return null;
        }

        $code = $match[1];
        $length = strlen($code);
        if ($country === 'de' && $length !== 5) {
            return null;
        }
        if (($country === 'at' || $country === 'ch') && $length !== 4) {
            return null;
        }
        if ($country === null && $length !== 4 && $length !== 5) {
            return null;
        }

        $city = $this->collapseWhitespace($match[2]);

        return ['postal' => $code, 'city' => $city];
    }

    /**
     * The street line of the address. Lines such as "Gebäude C-18" or
     * "Halle 5" also hold a letter and a digit, so a line that ends in a house
     * number ("Sokratesplatz 3", "Am Markt 5a") or names a street wins. On a
     * tie the line right above the postal code wins, then the first one.
     *
     * @param  list<string>  $lines
     */
    private function pickStreet(array $lines, ?int $postalIndex): string
    {
        $order = [];
        if ($postalIndex !== null && $postalIndex > 0) {
            $order[] = $postalIndex - 1;
        }
        foreach (array_keys($lines) as $i) {
            if ($i !== $postalIndex && ! in_array($i, $order, true)) {
                $order[] = $i;
            }
        }

        $best = '';
        $bestScore = -1;
        foreach ($order as $i) {
            $line = $lines[$i];
            if (! $this->looksLikeStreet($line)) {
                continue;
            }
            $score = $this->streetScore($line);
            if ($score > $bestScore) {
                $best = $line;
                $bestScore = $score;
            }
        }

        return $best;
    }

    private function streetScore(string $line): int
    {
        $score = 0;
        // Words, then a house number at the end: "Sokratesplatz 3", "Hauptstr. 12-14", "Am Markt 5a".
        if (preg_match('/^\p{L}[\p{L}\p{M}.\'’ \-]*\s\d+\s?[a-z]?(?:\s?[-\/]\s?\d+\s?[a-z]?)?$/iu', $line) === 1) {
            $score += 2;
        }
        if (preg_match('/(?:stra(?:ß|ss)e|weg|platz|allee|gasse|ring|damm|ufer|chaussee|markt|steig|pfad)\b|str\./iu', $line) === 1) {
            $score += 1;
        }

        return $score;
    }

    private function looksLikeStreet(string $line): bool
    {
        return preg_match('/\p{L}/u', $line) === 1
            && preg_match('/\d/', $line) === 1
            && preg_match('/^\d{4,5}\b/u', $line) !== 1;
    }

    private function displayHasPostal(string $displayName, string $postal): bool
    {
        return preg_match('/(?<!\d)'.preg_quote($postal, '/').'(?!\d)/u', $displayName) === 1;
    }

    private function displayContains(string $displayName, ?string $city): bool
    {
        if ($city === null || $city === '') {
            return true;
        }

        return mb_stripos($displayName, $city) !== false;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function looseCandidates(array $lines): array
    {
        $candidates = [implode(', ', $lines)];
        if (count($lines) > 1) {
            $candidates[] = implode(', ', array_slice($lines, 1));
            $candidates[] = $lines[count($lines) - 1];
        }

        return $this->unique($candidates);
    }

    /**
     * @return list<string>
     */
    private function cityCandidates(string $city): array
    {
        $city = $this->collapseWhitespace($city);
        if ($city === '') {
            return [];
        }

        $candidates = [$city];

        // "Leipzig OT Liebertwolkwitz" / "Halle (Saale)" / "Kelbra / Kyffhäuser"
        $withoutSuffix = preg_split('/\s+(?:OT|Ortsteil)\s+/iu', $city)[0];
        $candidates[] = preg_replace('/\s*\([^)]*\)/u', '', $withoutSuffix);
        $candidates[] = trim(explode('/', $withoutSuffix)[0]);
        // "Leipzig Nord" is a station, the town is in front.
        $candidates[] = preg_replace('/[\s-]+(?:Nord|Süd|Ost|West|Mitte)$/iu', '', $withoutSuffix);
        // "Dresden Tolkewitz": the town in front is close enough.
        if (preg_match('/^(\p{L}{5,})\s/u', $withoutSuffix, $match) === 1) {
            $candidates[] = $match[1];
        }

        return $this->unique($candidates);
    }

    /**
     * @param  array<string, string>  $query
     * @return array{lat: float, lon: float, display_name: string}|null
     */
    private function lookup(string $kind, string $value, array $query): ?array
    {
        // `false` marks a known miss; the cache cannot hold null.
        $key = 'geocode:' . $kind . ':' . sha1(mb_strtolower($value));
        $found = Cache::get($key) ?? $this->inTurn(function () use ($key, $query) {
            $cached = Cache::get($key);
            $rows = $cached === null ? $this->call($query + ['limit' => 1]) : null;
            if ($rows === null) {
                return $cached;
            }

            $result = $rows === [] ? false : $this->position($rows[0]);
            Cache::put($key, $result, $result ? now()->addDays(self::HIT_TTL_DAYS) : now()->addHours(self::MISS_TTL_HOURS));

            return $result;
        });

        return is_array($found) ? $found : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{lat: float, lon: float, display_name: string}
     */
    private function position(array $row): array
    {
        return [
            'lat' => (float) $row['lat'],
            'lon' => (float) $row['lon'],
            'display_name' => (string) ($row['display_name'] ?? ''),
        ];
    }

    /**
     * Searches of several screens, and those of a page that was left, run side by side.
     * Here they line up. Returns null if it takes too long or the service is paused.
     */
    private function inTurn(Closure $search): mixed
    {
        if ($this->pausedUntil() !== null) {
            return null;
        }

        try {
            return Cache::lock('geocode:turn', self::TURN_SECONDS)->block(self::TURN_WAIT_SECONDS, $search);
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * The hits, or null when the service did not answer.
     *
     * @param  array<string, string|int>  $query
     * @return list<array<string, mixed>>|null
     */
    private function call(array $query): ?array
    {
        // The one before may have paused the service.
        if ($this->pausedUntil() !== null) {
            return null;
        }
        $this->throttle();

        $query += ['format' => 'json'];
        $explicit = trim((string) ($query['countrycodes'] ?? ''));
        if ($explicit === '') {
            $countries = trim((string) config('services.nominatim.countrycodes', ''));
            if ($countries !== '') {
                $query['countrycodes'] = $countries;
            }
        }

        try {
            $response = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->timeout((int) config('services.nominatim.timeout', 8))
                ->get((string) config('services.nominatim.url'), $query);
        } catch (\Throwable $e) {
            Log::warning('Geocoding request failed', ['query' => $query, 'error' => $e->getMessage()]);
            // Guzzle says only in the one before why it cannot read an answer.
            $this->rememberFailure($query, error: implode(' / ', array_filter([$e->getMessage(), $this->cause($e)])));
            $this->pause();

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Geocoding request rejected', ['query' => $query, 'status' => $response->status()]);
            $this->rememberFailure($query, $response);
            if ($response->status() === 400) {
                // Only this name is of no use, not the service.
                return [];
            }
            $this->pause((int) $response->header('Retry-After'));

            return null;
        }

        $data = $response->json();
        if (! is_array($data)) {
            $this->rememberFailure($query, $response);
            $this->pause();

            return null;
        }

        return array_values(array_filter($data, fn ($row) => isset($row['lat'], $row['lon'])));
    }

    private function cause(\Throwable $e): ?string
    {
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
            $last = $e->getMessage();
        }

        return $last ?? null;
    }

    private function pause(int $seconds = 0): void
    {
        $until = now()->addSeconds(min(max($seconds, self::PAUSE_MINUTES * 60), 3600));
        Cache::put(self::PAUSED_KEY, $until->getTimestamp(), $until);
    }

    /**
     * Without the place that was searched: a message of cURL, or a page with an error, may repeat it.
     *
     * @param  array<string, string|int>  $query
     */
    private function rememberFailure(array $query, ?Response $response = null, string $error = ''): void
    {
        $words = [];
        foreach (array_intersect_key($query, array_flip(['q', 'street', 'postalcode', 'city'])) as $value) {
            array_push($words, (string) $value, rawurlencode((string) $value), urlencode((string) $value), e((string) $value));
        }
        $text = preg_replace('/\?\S*/', '?…', mb_scrub($response?->body() ?? $error)) ?? '';

        $failure = [
            'at' => now()->toIso8601String(),
            'server' => gethostname().' '.config('app.url'),
            'status' => $response?->status(),
            'retry_after' => $response?->header('Retry-After') ?: null,
            'answered_by' => $response?->header('Server') ?: null,
            'text' => mb_substr(str_ireplace($words, '…', $text), 0, 500),
        ];
        $last = Cache::get(self::FAILURES_KEY);
        Cache::put(
            self::FAILURES_KEY,
            array_slice([$failure, ...is_array($last) ? $last : []], 0, self::FAILURES_KEPT),
            now()->addDays(30),
        );
    }

    private function throttle(): void
    {
        $interval = (float) config('services.nominatim.min_interval', 1.1);
        $last = Cache::get('geocode:last-call');
        if ($interval > 0 && is_numeric($last)) {
            // The clock of another server may be ahead.
            $wait = min($interval, $interval - (microtime(true) - (float) $last));
            if ($wait > 0) {
                usleep((int) round($wait * 1_000_000));
            }
        }

        Cache::put('geocode:last-call', microtime(true), now()->addMinute());
    }

    /**
     * @return list<string>
     */
    private function splitLines(string $address): array
    {
        $parts = preg_split('/[\r\n]+/', $address) ?: [];
        $lines = [];
        foreach ($parts as $part) {
            $part = $this->collapseWhitespace($part);
            if ($part !== '') {
                $lines[] = $part;
            }
        }

        return $lines;
    }

    private function collapseWhitespace(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function unique(array $values): array
    {
        $seen = [];
        foreach ($values as $value) {
            $value = $this->collapseWhitespace((string) $value);
            if ($value !== '') {
                $seen[mb_strtolower($value)] = $value;
            }
        }

        return array_values($seen);
    }
}
