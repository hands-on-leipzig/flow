<?php

declare(strict_types=1);

namespace App\Print;

/**
 * Team of a slot entry. Plan numbers start at 1 in every program, so the number alone does not name a team.
 */
final class SlotTeamLookup
{
    /**
     * Plans from before joint slot blocks were written per program have entries without a program.
     * There the team is only certain when a single program has this number.
     *
     * @param  array<int, array<int, object>>  $teams  program => plan number => team
     */
    public static function find(array $teams, int $program, int $number): ?object
    {
        if ($number < 1) {
            return null;
        }
        if ($program > 0) {
            return $teams[$program][$number] ?? null;
        }
        $hits = array_column($teams, $number);

        return count($hits) === 1 ? $hits[0] : null;
    }
}
