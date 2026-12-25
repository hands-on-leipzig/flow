<?php

namespace App\Support;

use App\Enums\FirstProgram;
use Illuminate\Support\Collection;

/**
 * "Forschung/Projekte auf der Bühne": one activity per presentation in the plan.
 * Print and slide shows are made before the teams are known and keep showing one block without teams.
 */
final class StagePresentationBlock
{
    /** Program => activity code; the plan parameter with the number of presentations has the same name. */
    public const CODES = [
        FirstProgram::CHALLENGE->value => 'c_presentations',
        FirstProgram::FUTURE_8->value => 'f8_presentations',
    ];

    /** Everything that names the team, in activity rows and in the public plan. */
    private const TEAM_FIELDS = [
        'team', 'team_name', 'jury_team', 'jury_team_id', 'jury_team_name', 'jury_team_number_hot', 'jury_team_noshow',
    ];

    /**
     * @param  Collection<int, object>  $rows  Rows of ActivityFetcherService, one per activity and room.
     * @return Collection<int, object>
     */
    public static function mergeRows(Collection $rows): Collection
    {
        $merged = self::merge(
            $rows->map(fn (object $row) => (array) $row)->all(),
            fn (array $row) => $row['activity_group_id'].':'.($row['room_id'] ?? ''),
        );

        return collect($merged)->map(fn (array $row) => (object) $row);
    }

    /**
     * @param  list<array<string, mixed>>  $activities  Activities of one group in the public plan.
     * @return list<array<string, mixed>>
     */
    public static function mergeActivities(array $activities): array
    {
        return self::merge($activities, fn (array $activity) => (string) ($activity['room']['room_id'] ?? ''));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  callable(array<string, mixed>): string  $keyOf
     * @return list<array<string, mixed>>
     */
    private static function merge(array $items, callable $keyOf): array
    {
        $result = [];
        $positions = [];
        foreach ($items as $item) {
            $code = (string) ($item['activity_type_code'] ?? '');
            if (! in_array($code, self::CODES, true)) {
                $result[] = $item;

                continue;
            }
            $key = $code.':'.$keyOf($item);
            if (! isset($positions[$key])) {
                foreach (self::TEAM_FIELDS as $field) {
                    if (array_key_exists($field, $item)) {
                        $item[$field] = null;
                    }
                }
                $positions[$key] = count($result);
                $result[] = $item;

                continue;
            }
            $block = &$result[$positions[$key]];
            $block['start_time'] = min($block['start_time'], $item['start_time']);
            $block['end_time'] = max($block['end_time'], $item['end_time']);
            unset($block);
        }

        return $result;
    }
}
