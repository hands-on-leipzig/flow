<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use Tests\Support\ActsAsEventUser;
use Tests\TestCase;

class PrintQrSheetLogoLayoutApiTest extends TestCase
{
    use ActsAsEventUser;

    public function test_404_for_an_unknown_event(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Needs sqlite.');
        }
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        $this->actingAsEventUser([99]);
        \Illuminate\Support\Facades\Schema::dropAllTables();
        \Illuminate\Support\Facades\Schema::create('event', function ($table) {
            $table->unsignedInteger('id')->primary();
        });

        $this->getJson('/api/print/99/qr-sheet/logo-layout')
            ->assertStatus(404)
            ->assertExactJson(['error' => 'Event not found']);
    }
}
