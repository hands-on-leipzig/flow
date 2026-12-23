<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The single source for "the current season".
 *
 * m_season may already hold future seasons, so the highest id or year is
 * not the current one. A season runs from 1 May of its year to 30 April of
 * the next year.
 */
class SeasonService
{
    /** First month of a new season (May). */
    private const SEASON_START_MONTH = 5;

    /** Year of the season running today, e.g. 2026 from May 2026 to April 2027. */
    public static function currentSeasonYear(): int
    {
        $month = (int) date('n');
        $year = (int) date('Y');

        return $month < self::SEASON_START_MONTH ? $year - 1 : $year;
    }

    /**
     * Id of the season running today. If its row is missing, take the newest
     * season that has already started, never one from the future.
     */
    public static function currentSeasonId(): int
    {
        $id = DB::table('m_season')
            ->where('year', '<=', self::currentSeasonYear())
            ->orderByDesc('year')
            ->value('id');

        if ($id === null) {
            throw new RuntimeException('Keine aktuelle Saison in m_season gefunden.');
        }

        return (int) $id;
    }
}
