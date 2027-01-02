<?php

namespace App\Support;

use App\Models\Event;
use Illuminate\Support\Facades\DB;

/**
 * The team count the plan has to match under Ablauf > Allgemein, per program.
 *
 * Normally the registered teams. In a qualification (level 2) or the finale (level 3) the Challenge and
 * Future teams are registered late but always fill the event, so there the capacity counts. Explore teams
 * register as usual on every level. The team pages always compare with the registration.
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
     * Team counts of the plan. Without a stored value the default applies, as on the schedule page and in the generator.
     *
     * @return array<string, int> parameter name => team count
     */
    public static function planned(int $planId): array
    {
        return DB::table('m_parameter as mp')
            ->leftJoin('plan_param_value as ppv', fn ($join) => $join->on('ppv.parameter', '=', 'mp.id')->where('ppv.plan', $planId))
            ->whereIn('mp.name', ['c_teams', 'e_teams', 'f8_teams'])
            ->selectRaw('mp.name as name, COALESCE(ppv.set_value, mp.value) as value')
            ->pluck('value', 'name')
            ->map(fn ($value) => (int) $value)
            ->all();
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
