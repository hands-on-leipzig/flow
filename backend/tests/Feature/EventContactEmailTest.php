<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EventContactEmailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        foreach (['event_program', 'event', 'm_first_program'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('m_first_program', function (Blueprint $t) {
            $t->unsignedInteger('id')->primary();
            $t->string('name')->nullable();
            $t->unsignedInteger('sequence')->nullable();
        });
        Schema::create('event', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name')->nullable();
        });
        Schema::create('event_program', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('event');
            $t->unsignedInteger('first_program');
            $t->unsignedInteger('draht_id')->nullable();
        });
        DB::table('event')->insert(['id' => 1, 'name' => 'Event']);
        DB::table('event_program')->insert([
            ['event' => 1, 'first_program' => 2, 'draht_id' => 20],
            ['event' => 1, 'first_program' => 3, 'draht_id' => 30],
            ['event' => 1, 'first_program' => 8, 'draht_id' => null],
        ]);
        config(['services.draht_api.base_url' => 'https://draht.test']);
    }

    public function test_contacts_of_all_programs_without_duplicates_and_invalid_ones(): void
    {
        Http::fake([
            '*/events/20/*' => Http::response(['contact' => [
                ['contact' => 'A', 'contact_email' => ' a@example.org '],
                ['contact' => 'B', 'contact_email' => 'no address'],
                ['contact' => 'C'],
            ]]),
            '*/events/30/*' => Http::response(['contact' => serialize([
                ['contact_email' => 'A@example.org'],
                ['contact_email' => 'd@example.org'],
            ])]),
        ]);

        $this->getJson('/api/admin/cockpit/events/1/contact-emails')->assertOk()
            ->assertExactJson(['emails' => ['a@example.org', 'd@example.org'], 'answered' => true]);
    }

    public function test_a_failed_program_is_reported_and_no_contact_is_an_answer(): void
    {
        Http::fake([
            '*/events/20/*' => Http::response(['contact' => null]),
            '*/events/30/*' => Http::sequence()->push('', 500)->push(['contact' => []]),
        ]);

        $url = '/api/admin/cockpit/events/1/contact-emails';
        $this->getJson($url)->assertExactJson(['emails' => [], 'answered' => false]);
        $this->getJson($url)->assertExactJson(['emails' => [], 'answered' => true]);
    }
}
