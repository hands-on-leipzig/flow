<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use App\Models\EventProgram;
use App\Support\CountryCode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DrahtEventCountryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.draht_api.base_url' => 'http://draht.test', 'services.draht_api.key' => 'test']);
        if (! Schema::hasTable('event')) {
            Schema::create('event', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name')->nullable();
            });
        }
        if (! Schema::hasColumn('event', 'country')) {
            (require database_path('migrations/2026_12_28_100000_add_country_to_event.php'))->up();
        }
    }

    public function test_country_from_draht_is_stored_and_kept_when_draht_sends_none(): void
    {
        DB::table('event')->where('id', 991)->delete();
        DB::table('event')->insert($this->eventRow());
        $event = Event::query()->withoutEagerLoads()->findOrFail(991);
        $program = new EventProgram(['first_program' => 2, 'draht_id' => 77]);
        $program->setRelation('firstProgram', null);
        $event->setRelation('programs', $event->newCollection([$program]));

        Http::fakeSequence('http://draht.test/*')
            ->push(['id' => 77, 'country' => 'AT', 'teams' => [], 'capacity_teams' => 8])
            ->push(['id' => 77, 'country' => '', 'teams' => [], 'capacity_teams' => 8]);
        $draht = app(DrahtController::class);

        $draht->fetchScheduleData($event, persistDetach: false);
        $this->assertSame('at', DB::table('event')->where('id', 991)->value('country'));

        $draht->fetchScheduleData($event, persistDetach: false);
        $this->assertSame('at', DB::table('event')->where('id', 991)->value('country'));
        $this->assertFalse($event->isDirty());
    }

    public function test_country_is_read_from_address_and_name(): void
    {
        $this->assertSame('at', CountryCode::fromVenue("WIFI\r\nMariazeller Straße 97\r\nAT-3100 St. Pölten", 'St. Pölten'));
        $this->assertSame('ch', CountryCode::fromVenue("Oberdorf 10\n5636 Benzenschwil\nSchweiz", 'Freiamt'));
        $this->assertSame('de', CountryCode::fromVenue("Gangolfsweg 52\n52076 Aachen", 'Aachen'));
        $this->assertSame('at', CountryCode::fromVenue('', 'Zu Hause - AT'));
        $this->assertSame('at', CountryCode::fromVenue(null, 'Qualifikation Österreich - Weinviertel'));
        $this->assertNull(CountryCode::fromVenue("Scalärastraße 17\n7000 Chur", 'Chur'));
        $this->assertNull(CountryCode::fromVenue(null, 'Finale 2026/27'));
    }

    public function test_draht_without_country_uses_the_address_or_the_map(): void
    {
        config(['services.nominatim.url' => 'http://map.test/search', 'services.nominatim.min_interval' => 0]);
        Http::fake([
            'http://draht.test/*/77/*' => Http::response(['id' => 77, 'teams' => [], 'capacity_teams' => 8, 'address' => "Straße 97\nAT-3100 St. Pölten"]),
            'http://draht.test/*/78/*' => Http::response(['id' => 78, 'teams' => [], 'capacity_teams' => 8, 'address' => "Testgasse 17\n7000 Chur"]),
            'http://map.test/*' => Http::response([['lat' => '46.8', 'lon' => '9.5', 'display_name' => '17, Testgasse, Chur, 7000, Schweiz / Suisse']]),
        ]);

        foreach ([77 => 'at', 78 => 'ch'] as $drahtId => $expected) {
            DB::table('event')->where('id', 991)->delete();
            DB::table('event')->insert(['name' => 'Ort'] + $this->eventRow());
            $event = Event::query()->withoutEagerLoads()->findOrFail(991);
            $program = new EventProgram(['first_program' => 2, 'draht_id' => $drahtId]);
            $program->setRelation('firstProgram', null);
            $event->setRelation('programs', $event->newCollection([$program]));

            app(DrahtController::class)->show($event);
            $this->app->terminate();

            $this->assertSame($expected, DB::table('event')->where('id', 991)->value('country'));
        }
    }

    /** @return array<string, mixed> Other tests may have created the table with required columns. */
    private function eventRow(): array
    {
        $values = [
            'id' => 991, 'name' => 'St. Pölten', 'slug' => 'st-poelten', 'regional_partner' => 1,
            'level' => 1, 'season' => 1, 'date' => '2026-12-01', 'days' => 1,
        ];

        return array_intersect_key($values, array_flip(Schema::getColumnListing('event')));
    }
}
