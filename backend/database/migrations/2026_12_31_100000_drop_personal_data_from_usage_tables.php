<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usage numbers refer to events, never to people. Removes accounts, IP hashes and browser details
 * together with their stored content. The rows stay, so all counts and times are preserved.
 */
return new class extends Migration
{
    private const VISIT_COLUMNS = [
        'user_agent',
        'referrer',
        'ip_hash',
        'accept_language',
        'screen_width',
        'screen_height',
        'viewport_width',
        'viewport_height',
        'device_pixel_ratio',
        'touch_support',
        'connection_type',
        'source',
    ];

    private const COLUMNS = [
        's_one_link_access' => self::VISIT_COLUMNS,
        's_surface_access' => self::VISIT_COLUMNS,
        's_display_session' => ['user_agent', 'ip_hash'],
        's_pdf_download' => ['user'],
        's_generator' => ['user'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            // Only existing columns, so an interrupted run can be repeated.
            $columns = array_values(array_intersect($columns, Schema::getColumnListing($table)));
            if ($columns === []) {
                continue;
            }

            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (array_intersect($foreignKey['columns'], $columns) !== []) {
                    // SQLite has no foreign key names and expects the columns instead.
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($foreignKey['name'] ?? $foreignKey['columns']));
                }
            }

            foreach (Schema::getIndexes($table) as $index) {
                if (array_intersect($index['columns'], $columns) !== []) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
                }
            }

            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
        }
    }

    public function down(): void
    {
        // The deleted data cannot be restored, and the code no longer uses the columns.
    }
};
