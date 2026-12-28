<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use App\Models\EventProgram;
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
