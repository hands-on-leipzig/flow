<?php

namespace App\Support;

use App\Models\Event;

/**
 * The team count the plan has to match, per program.
 *
 * Normally the registered teams. In a qualification (level 2) or the finale (level 3) the Challenge and
 * Future teams are registered late but always fill the event, so there the capacity counts. Explore teams
 * register as usual on every level.
 *
 * The frontend has the same rule in utils/expectedTeamCount.ts.
 */
class ExpectedTeamCount
{
    private const LEVELS_BY_CAPACITY = [2, 3];

    public static function usesCapacity(Event $event, ?string $programName): bool
    {
        return in_array((int) $event->level, self::LEVELS_BY_CAPACITY, true)
            && (strcasecmp((string) $programName, ProgramCatalog::CHALLENGE) === 0 || ProgramCatalog::isFuture($programName));
    }

    /**
     * @param  array<string, mixed>|null  $drahtProgram  one entry of the DRAHT payload's programs
     */
    public static function for(Event $event, ?array $drahtProgram): int
    {
        if (self::usesCapacity($event, $drahtProgram['name'] ?? null)) {
            return (int) ($drahtProgram['capacity'] ?? 0);
        }

        return self::registered($drahtProgram);
    }

    /**
     * @param  array<string, mixed>|null  $drahtProgram
     */
    public static function registered(?array $drahtProgram): int
    {
        $teams = $drahtProgram['teams'] ?? [];

        return is_array($teams) ? count($teams) : 0;
    }
}
