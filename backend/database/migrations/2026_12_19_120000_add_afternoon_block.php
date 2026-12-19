<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One planner-defined block per plan inside the Nachmittag list (extra_block.type = afternoon).
 * It carries its own pauses. Its m_activity_type_detail rows (g_/c_/f8_afternoon_block) and their
 * m_visibility come with the main tables export, not from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['buffer_before' => 'type', 'buffer_after' => 'buffer_before'] as $column => $after) {
            if (! Schema::hasColumn('extra_block', $column)) {
                Schema::table('extra_block', function (Blueprint $table) use ($column, $after) {
                    $table->unsignedInteger($column)->nullable()->after($after);
                });
            }
        }

        $this->setTypes(['free', 'slot', 'afternoon']);
    }

    public function down(): void
    {
        $ids = DB::table('extra_block')->where('type', 'afternoon')->pluck('id');
        DB::table('activity')->whereIn('extra_block', $ids)->delete();
        DB::table('extra_block')->whereIn('id', $ids)->delete();
        $this->setTypes(['free', 'slot']);

        foreach (['buffer_before', 'buffer_after'] as $column) {
            if (Schema::hasColumn('extra_block', $column)) {
                Schema::table('extra_block', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    /** @param  list<string>  $types */
    private function setTypes(array $types): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $list = implode(',', array_map(fn (string $type) => "'{$type}'", $types));
        DB::statement("ALTER TABLE extra_block MODIFY type ENUM({$list}) NOT NULL DEFAULT 'free'");
    }
};
