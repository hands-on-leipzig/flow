<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use Tests\TestCase;

class PrintQrSheetLogoLayoutApiTest extends TestCase
{
    public function test_404_for_an_unknown_event(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Needs sqlite.');
        }
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);
        \Illuminate\Support\Facades\Schema::dropAllTables();
        \Illuminate\Support\Facades\Schema::create('event', function ($table) {
            $table->unsignedInteger('id')->primary();
        });

        $this->getJson('/api/print/99/qr-sheet/logo-layout')
            ->assertStatus(404)
            ->assertExactJson(['error' => 'Event not found']);
    }
}
