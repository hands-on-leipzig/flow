<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A referee sheet belongs to team and round, not to a match row.
 * Regenerating the plan replaces every match row with new ids, so sheets keyed by match fell out of the results.
 *
 * Sheets whose match still exists get its round. Sheets whose match is gone keep round NULL;
 * `php artisan scor:reattach-sheets {event}` assigns them.
 */
return new class extends Migration
{
    private const OLD_UNIQUE = 'scor_sheet_event_kind_team_match';

    private const NEW_UNIQUE = 'scor_sheet_event_kind_team_round';

    public function up(): void
    {
        if (! Schema::hasTable('scor_sheet')) {
            return;
        }

        if (! Schema::hasColumn('scor_sheet', 'round')) {
            Schema::table('scor_sheet', function (Blueprint $table) {
                $table->unsignedSmallInteger('round')->nullable()->after('match');
            });
        }

        DB::table('scor_sheet')->where('kind', 'jury')->update(['round' => 0]);
        $this->backfillReferee();
        $this->releaseDuplicates();

        if (! Schema::hasIndex('scor_sheet', self::NEW_UNIQUE)) {
            Schema::table('scor_sheet', function (Blueprint $table) {
                $table->unique(['event', 'kind', 'team', 'round'], self::NEW_UNIQUE);
            });
        }
        if (Schema::hasIndex('scor_sheet', self::OLD_UNIQUE)) {
            Schema::table('scor_sheet', function (Blueprint $table) {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('scor_sheet') || ! Schema::hasColumn('scor_sheet', 'round')) {
            return;
        }

        if (! Schema::hasIndex('scor_sheet', self::OLD_UNIQUE)) {
            Schema::table('scor_sheet', function (Blueprint $table) {
                $table->unique(['event', 'kind', 'team', 'match'], self::OLD_UNIQUE);
            });
        }
        if (Schema::hasIndex('scor_sheet', self::NEW_UNIQUE)) {
            Schema::table('scor_sheet', function (Blueprint $table) {
                $table->dropUnique(self::NEW_UNIQUE);
            });
        }
        Schema::table('scor_sheet', function (Blueprint $table) {
            $table->dropColumn('round');
        });
    }

    private function backfillReferee(): void
    {
        if (! Schema::hasTable('match')) {
            return;
        }
        $sheets = DB::table('scor_sheet')->where('kind', 'referee')->whereNull('round')->get(['id', 'match']);
        $rounds = DB::table('match')
            ->whereIn('id', $sheets->pluck('match')->unique()->all())
            ->pluck('round', 'id');
        foreach ($sheets as $sheet) {
            $round = $rounds[(int) $sheet->match] ?? null;
            if ($round !== null) {
                DB::table('scor_sheet')->where('id', $sheet->id)->update(['round' => (int) $round]);
            }
        }
    }

    /**
     * Two sheets for one team and round can exist when a referee opened the regenerated match anew.
     * The confirmed, then the most recent one keeps the round; the others stay for scor:reattach-sheets.
     */
    private function releaseDuplicates(): void
    {
        $groups = DB::table('scor_sheet')
            ->where('kind', 'referee')
            ->whereNotNull('round')
            ->get(['id', 'event', 'team', 'round', 'confirmed_referee', 'confirmed_team', 'updated_at'])
            ->groupBy(fn ($sheet) => $sheet->event.'-'.$sheet->team.'-'.$sheet->round);
        foreach ($groups as $sheets) {
            if ($sheets->count() < 2) {
                continue;
            }
            $keep = $sheets->sortByDesc(fn ($sheet) => sprintf(
                '%d|%s|%010d',
                (bool) $sheet->confirmed_referee && (bool) $sheet->confirmed_team ? 1 : 0,
                (string) $sheet->updated_at,
                (int) $sheet->id,
            ))->first();
            DB::table('scor_sheet')
                ->whereIn('id', $sheets->pluck('id')->reject(fn ($id) => $id === $keep->id)->all())
                ->update(['round' => null]);
        }
    }
};
