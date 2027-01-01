<?php

declare(strict_types=1);

namespace App\Print;

use App\Support\ExploreGroupColor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two Explore groups on one day: who belongs to the morning and who to the afternoon.
 * Teams and judge lanes are counted over both groups, the first ones are the morning.
 * With one group (or only one with teams) nothing is split and nothing is labelled.
 */
final class ExploreGroups
{
    public const MORNING = 1;

    public const AFTERNOON = 2;

    /** m_role „Gutachter:in“, one group per lane */
    public const JUDGE_ROLE = 9;

    /** m_role „Gutachter:innen-Verantwortliche:r“: with two groups the morning, role 38 has the afternoon */
    public const JUDGE_LEAD_ROLE = 32;

    private function __construct(
        private readonly bool $two,
        private readonly int $firstTeams,
        private readonly int $firstLanes,
    ) {}

    public static function forPlan(int $planId): self
    {
        if (! Schema::hasTable('m_parameter') || ! Schema::hasTable('plan_param_value')) {
            return new self(false, 0, 0);
        }

        // Plain read of the values (the set value of the plan, else the default), the same ones PlanParameter gives
        $values = DB::table('m_parameter as mp')
            ->leftJoin('plan_param_value as ppv', function ($join) use ($planId) {
                $join->on('ppv.parameter', '=', 'mp.id')->where('ppv.plan', '=', $planId);
            })
            ->whereIn('mp.name', ['e1_teams', 'e2_teams', 'e1_lanes'])
            ->selectRaw('mp.name as name, COALESCE(ppv.set_value, mp.value) as value')
            ->pluck('value', 'name');

        $first = (int) ($values['e1_teams'] ?? 0);

        return new self($first > 0 && (int) ($values['e2_teams'] ?? 0) > 0, $first, (int) ($values['e1_lanes'] ?? 0));
    }

    public function active(): bool
    {
        return $this->two;
    }

    /** 1 (morning) or 2 (afternoon) for the n-th Explore team, null with one group. */
    public function ofTeam(int $number): ?int
    {
        return $this->two && $number > 0 ? ($number <= $this->firstTeams ? self::MORNING : self::AFTERNOON) : null;
    }

    /** 1 (morning) or 2 (afternoon) for the n-th judge group, null with one group. */
    public function ofLane(int $number): ?int
    {
        return $this->two && $number > 0 ? ($number <= $this->firstLanes ? self::MORNING : self::AFTERNOON) : null;
    }

    /** The group an activity carries (`explore_group` 1/2), null with one group. */
    public function ofActivity(mixed $group): ?int
    {
        $n = (int) $group;

        return $this->two && ($n === self::MORNING || $n === self::AFTERNOON) ? $n : null;
    }

    /** "Gutachter:in (Gutachter:innen-Gruppe 2, Nachmittag)"; unchanged for other roles and with one group. */
    public function roleCaption(string $caption, int $role, ?int $lane): string
    {
        $group = match ($role) {
            self::JUDGE_ROLE => $this->ofLane((int) $lane),
            self::JUDGE_LEAD_ROLE => $this->two ? self::MORNING : null,
            default => null,
        };

        return self::withLabel($caption, $group);
    }

    /** Adds the half of the day, unless the text says it already: "Beratung (alle, Nachmittag)". */
    public static function withLabel(string $text, ?int $group): string
    {
        if ($group === null || str_contains($text, self::label($group))) {
            return $text;
        }

        return str_ends_with($text, ')')
            ? substr($text, 0, -1).', '.self::label($group).')'
            : $text.' ('.self::label($group).')';
    }

    /** For alphabetical lists: morning before afternoon. */
    public static function compareText(string $a, string $b): int
    {
        $key = fn (string $text) => str_replace(['Vormittag', 'Nachmittag'], ['1', '2'], $text);

        return strcasecmp($key($a), $key($b));
    }

    public static function label(int $group): string
    {
        return $group === self::MORNING ? 'Vormittag' : 'Nachmittag';
    }

    /** Hex with a leading #. */
    public static function color(int $group): string
    {
        return $group === self::MORNING ? ExploreGroupColor::MORNING : ExploreGroupColor::AFTERNOON;
    }
}
