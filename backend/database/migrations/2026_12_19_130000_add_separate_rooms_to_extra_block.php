<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Own Nachmittag blocks: one for the shared stage, or one per program with separate rooms.
 * The flag tells the two apart, so each keeps its entries while the other is in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('extra_block', 'separate_rooms')) {
            return;
        }

        Schema::table('extra_block', function (Blueprint $table) {
            $table->boolean('separate_rooms')->default(false)->after('buffer_after');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('extra_block', 'separate_rooms')) {
            return;
        }

        // Without the flag they would pass for a second shared block.
        $ids = DB::table('extra_block')->where('type', 'afternoon')->where('separate_rooms', true)->pluck('id');
        DB::table('activity')->whereIn('extra_block', $ids)->delete();
        DB::table('extra_block')->whereIn('id', $ids)->delete();

        Schema::table('extra_block', fn (Blueprint $table) => $table->dropColumn('separate_rooms'));
    }
};
