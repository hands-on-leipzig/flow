<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One planner-defined block per plan inside the Nachmittag list (extra_block.type = afternoon).
 * It carries its own pauses. The g_ row is also the placeholder in afternoon_block_order.
 */
return new class extends Migration
{
    /** New code => free block whose activity type, sort position and visibility it takes over. */
    private const CODES = [
        'g_afternoon_block' => ['like' => 'g_free_block', 'name' => 'Eigener Block'],
        'c_afternoon_block' => ['like' => 'c_free_block', 'name' => 'Eigener Block Challenge'],
        'f8_afternoon_block' => ['like' => 'f8_free_block', 'name' => 'Eigener Block Future 8+'],
    ];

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

        foreach (self::CODES as $code => $def) {
            if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                continue;
            }

            $like = DB::table('m_activity_type_detail')->where('code', $def['like'])->first();
            if ($like === null) {
                continue;
            }

            $isPlaceholder = $code === 'g_afternoon_block';
            $row = (array) $like;
            unset($row['id']);

            $id = DB::table('m_activity_type_detail')->insertGetId([
                ...$row,
                'code' => $code,
                'name' => $def['name'],
                'presence' => 'punctual',
                'afternoon_chain' => $isPlaceholder ? 0 : null,
                'afternoon_default' => $isPlaceholder ? 10 : null,
                'afternoon_parameter' => null,
            ]);

            $roles = DB::table('m_visibility')->where('activity_type_detail', $like->id)->pluck('role');
            DB::table('m_visibility')->insert(
                $roles->map(fn ($role) => ['activity_type_detail' => $id, 'role' => $role])->all()
            );
        }
    }

    public function down(): void
    {
        $ids = DB::table('m_activity_type_detail')->whereIn('code', array_keys(self::CODES))->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('activity')->whereIn('activity_type_detail', $ids)->delete();
            DB::table('activity_group')->whereIn('activity_type_detail', $ids)->delete();
            DB::table('afternoon_block_order')->whereIn('activity_type_detail', $ids)->delete();
            DB::table('m_visibility')->whereIn('activity_type_detail', $ids)->delete();
            DB::table('m_activity_type_detail')->whereIn('id', $ids)->delete();
        }

        DB::table('extra_block')->where('type', 'afternoon')->delete();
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
