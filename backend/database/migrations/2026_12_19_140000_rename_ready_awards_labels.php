<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The pause applies after games only; after research on stage it is always five minutes. */
return new class extends Migration
{
    private const OLD_LABEL = 'Wechsel zur Preisverleihung';

    private const LABELS = [
        'c_ready_awards' => 'Wechsel vom Robot-Game zur Preisverleihung',
        'f8_ready_awards' => 'Wechsel vom Spiel zur Preisverleihung',
    ];

    public function up(): void
    {
        foreach (self::LABELS as $name => $label) {
            DB::table('m_parameter')->where('name', $name)->update(['ui_label' => $label]);
        }
    }

    public function down(): void
    {
        DB::table('m_parameter')
            ->whereIn('name', array_keys(self::LABELS))
            ->update(['ui_label' => self::OLD_LABEL]);
    }
};
