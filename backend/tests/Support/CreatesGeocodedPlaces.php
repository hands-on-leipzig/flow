<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Schema;

/** The table for towns, made by its own migration. */
trait CreatesGeocodedPlaces
{
    protected function createGeocodedPlaces(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Schema::dropIfExists('geocoded_place');
        (require database_path('migrations/2027_01_02_130000_create_geocoded_place_table.php'))->up();
    }
}
