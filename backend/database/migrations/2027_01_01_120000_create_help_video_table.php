<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Videos on the help start page. Entered by FLOW admins on each installation, so this is not a
 * main table: a main table export must never overwrite them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('help_video')) {
            Schema::create('help_video', function (Blueprint $table) {
                $table->increments('id');
                $table->string('title', 100);
                $table->string('url', 2000);
                $table->string('image_path')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('help_video');
    }
};
