<?php

namespace App\Support;

use App\Models\Event;
use App\Models\EventTeamMealCount;
use App\Models\EventVolunteerRoster;
use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * Numbers for ordering food and T-shirts for one event, teams and helpers together.
 *
 * Only counts leave this class, never names: the result may go to a supplier.
 * Helpers count unless they called off. Teams answer with a number per meal option, so what is
 * missing is worked out per team against the number of its people.
 */
final class EventOrderSummary
{
    /** A team with fewer children than this is worth a look: probably not everybody is entered yet. */
    private const FEW_CHILDREN = 3;

    /**
     * @return array{people: array<string, mixed>, meals: array<string, mixed>, shirts: array<string, mixed>}
     */
    public static function forEvent(Event $event): array
    {
        $teamIds = Team::query()->where('event', $event->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $breakdowns = $teamIds === [] ? [] : TeamPeopleCounts::breakdownsByTeamIdForEvent($event);
        $roster = self::roster($event);

        return [
            'people' => self::people($event, $teamIds, $breakdowns, $roster),
            'meals' => self::meals($event, $teamIds, $breakdowns, $roster),
            'shirts' => self::shirts($event, $roster),
        ];
    }

    /**
     * Who still owes an answer, by the same rules as the screen. A switched off question is never open.
     *
     * @param  array<int, int>  $peopleByTeam  team.id => number of people; teams without a known number are left out
     * @return array{teams: bool, helpers: bool}
     */
    public static function openAnswers(Event $event, array $peopleByTeam): array
    {
        if (! VolunteerCollectOptions::collectsMeal($event) && ! VolunteerCollectOptions::collectsTShirt($event)) {
            return ['teams' => false, 'helpers' => false];
        }

        $roster = self::roster($event);
        $breakdowns = array_map(fn (int $total) => ['total' => $total], $peopleByTeam);
        $meals = self::meals($event, array_keys($peopleByTeam), $breakdowns, $roster);

        return [
            'teams' => $meals['missing']['teams'] > 0,
            'helpers' => $meals['missing']['helpers'] > 0 || self::shirts($event, $roster)['missing']['helpers'] > 0,
        ];
    }

    /**
     * @return Collection<int, EventVolunteerRoster>
     */
    private static function roster(Event $event): Collection
    {
        return EventVolunteerRoster::query()
            ->where('event', $event->id)
            ->whereNull('cancelled_at')
            ->with(['person', 'detail'])
            ->get()
            ->filter(fn (EventVolunteerRoster $row) => $row->person !== null)
            ->values();
    }

    /**
     * @param  list<int>  $teamIds
     * @param  array<int, array<string, mixed>|null>  $breakdowns
     * @param  Collection<int, EventVolunteerRoster>  $roster
     * @return array<string, mixed>
     */
    private static function people(Event $event, array $teamIds, array $breakdowns, Collection $roster): array
    {
        $coaches = 0;
        $children = 0;
        $fewChildren = 0;
        $unknown = 0;
        foreach ($teamIds as $teamId) {
            $breakdown = $breakdowns[$teamId] ?? null;
            if ($breakdown === null) {
                $unknown++;

                continue;
            }
            $coaches += (int) $breakdown['coaches'];
            $children += (int) $breakdown['players'];
            if ((int) $breakdown['players'] < self::FEW_CHILDREN) {
                $fewChildren++;
            }
        }

        $assigned = StaffingAssignmentLabel::assignmentsByPerson($event->id);

        return [
            'adults' => ['teams' => $coaches, 'helpers' => $roster->count()],
            'children' => ['teams' => $children, 'helpers' => null],
            'total' => ['teams' => $coaches + $children, 'helpers' => $roster->count()],
            'hints' => [
                // Includes the teams without any.
                'teams_with_few_children' => $fewChildren,
                'teams_without_people_count' => $unknown,
                'people_counted_repeatedly' => self::repeatedPeople($breakdowns, $roster),
                'helpers_without_role' => $roster
                    ->filter(fn (EventVolunteerRoster $row) => empty($assigned[$row->person->id]))
                    ->count(),
            ],
        ];
    }

    /**
     * @param  list<int>  $teamIds
     * @param  array<int, array<string, mixed>|null>  $breakdowns
     * @param  Collection<int, EventVolunteerRoster>  $roster
     * @return array<string, mixed>
     */
    private static function meals(Event $event, array $teamIds, array $breakdowns, Collection $roster): array
    {
        $enabled = VolunteerCollectOptions::collectsMeal($event);
        // Reading must not create the default options, so an event without its own shows them unsaved.
        $labels = VolunteerMealOptions::labelMap(VolunteerMealOptions::optionsForEvent($event->id))
            ?: array_column(VolunteerMealOptions::defaults(), 'label', 'value');

        $teamCounts = array_fill_keys(array_keys($labels), 0);
        $answeredByTeam = array_fill_keys($teamIds, 0);
        if ($enabled && $teamIds !== []) {
            foreach (EventTeamMealCount::query()->whereIn('team', $teamIds)->get() as $row) {
                // Counts of a deleted option are no longer an answer.
                if (! isset($labels[$row->meal_value])) {
                    continue;
                }
                $teamCounts[$row->meal_value] += (int) $row->count;
                $answeredByTeam[(int) $row->team] += (int) $row->count;
            }
        }

        $teamsMissing = 0;
        $teamsAffected = 0;
        $surplus = 0;
        foreach ($enabled ? $teamIds : [] as $teamId) {
            if (($breakdowns[$teamId] ?? null) === null) {
                continue;
            }
            $open = (int) $breakdowns[$teamId]['total'] - $answeredByTeam[$teamId];
            if ($open > 0) {
                $teamsMissing += $open;
                $teamsAffected++;
            }
            $surplus += max(0, -$open);
        }

        $helperMeals = $enabled ? $roster->countBy(fn (EventVolunteerRoster $row) => (string) $row->detail?->meal) : collect();
        $rows = [];
        $helpersAnswered = 0;
        foreach ($labels as $value => $label) {
            $helpers = (int) $helperMeals->get($value, 0);
            $helpersAnswered += $helpers;
            $rows[] = ['key' => (string) $value, 'label' => $label, 'teams' => $teamCounts[$value], 'helpers' => $helpers];
        }
        $helpersMissing = $enabled ? $roster->count() - $helpersAnswered : 0;

        return [
            'enabled' => $enabled,
            'rows' => $rows,
            'missing' => ['teams' => $teamsMissing, 'helpers' => $helpersMissing],
            'total' => [
                'teams' => array_sum($teamCounts) + $teamsMissing,
                'helpers' => $helpersAnswered + $helpersMissing,
            ],
            'teams_missing' => $teamsAffected,
            'surplus' => $surplus,
        ];
    }

    /**
     * @param  Collection<int, EventVolunteerRoster>  $roster
     * @return array<string, mixed>
     */
    private static function shirts(Event $event, Collection $roster): array
    {
        $enabled = VolunteerCollectOptions::collectsTShirt($event);
        $counts = $enabled
            ? $roster->countBy(fn (EventVolunteerRoster $row) => $row->detail?->t_shirt_cut.':'.$row->detail?->t_shirt_size)
            : collect();

        $cuts = [];
        foreach (VolunteerRosterDetailFields::T_SHIRT_CUTS as $cut) {
            $cuts[] = ['key' => $cut, 'label' => VolunteerRosterDetailFields::exportLabel($cut)];
        }

        $rows = [];
        $totals = array_fill_keys(VolunteerRosterDetailFields::T_SHIRT_CUTS, 0);
        foreach (VolunteerRosterDetailFields::T_SHIRT_SIZES as $size) {
            $byCut = [];
            foreach (VolunteerRosterDetailFields::T_SHIRT_CUTS as $cut) {
                $byCut[$cut] = (int) $counts->get($cut.':'.$size, 0);
                $totals[$cut] += $byCut[$cut];
            }
            $rows[] = ['key' => $size, 'label' => $size, 'cuts' => $byCut, 'helpers' => array_sum($byCut)];
        }
        $answered = array_sum($totals);
        $missing = $enabled ? $roster->count() - $answered : 0;

        return [
            'enabled' => $enabled,
            'cuts' => $cuts,
            'rows' => $rows,
            // Without an answer the cut is unknown as well.
            'missing' => ['helpers' => $missing],
            'total' => ['cuts' => $totals, 'helpers' => $answered + $missing],
        ];
    }

    /**
     * How many adults are counted more than once: coaches of several teams, or coach and helper.
     * The same e-mail is the same person; without an e-mail the name decides.
     *
     * @param  array<int, array<string, mixed>|null>  $breakdowns
     * @param  Collection<int, EventVolunteerRoster>  $roster
     */
    private static function repeatedPeople(array $breakdowns, Collection $roster): int
    {
        $entries = [];
        foreach ($breakdowns as $breakdown) {
            foreach ($breakdown['persons'] ?? [] as $person) {
                if (($person['kind'] ?? '') === 'coach') {
                    $entries[] = [self::norm($person['email']), self::norm($person['firstname'].' '.$person['name'])];
                }
            }
        }
        foreach ($roster as $row) {
            $entries[] = [
                self::norm($row->person->email),
                self::norm($row->person->first_name.' '.$row->person->last_name),
            ];
        }

        $emailByName = [];
        foreach ($entries as [$email, $name]) {
            if ($email !== '' && $name !== '') {
                $emailByName[$name] ??= $email;
            }
        }

        $seen = [];
        foreach ($entries as [$email, $name]) {
            $email = $email !== '' ? $email : ($emailByName[$name] ?? '');
            $key = $email !== '' ? 'e:'.$email : 'n:'.$name;
            if ($key !== 'n:') {
                $seen[$key] = ($seen[$key] ?? 0) + 1;
            }
        }

        return count(array_filter($seen, fn (int $count) => $count > 1));
    }

    private static function norm(?string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $value)));
    }
}
