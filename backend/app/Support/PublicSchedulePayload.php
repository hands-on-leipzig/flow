<?php

namespace App\Support;

use App\Models\Event;
use App\Models\EventProgram;
use App\Models\FirstProgram;

/**
 * Public scheduleInformation JSON from already-fetched DRAHT data and optional plan times.
 * Level gating matches PublishController::scheduleInformation.
 */
final class PublicSchedulePayload
{
    /**
     * @param  array<string, mixed>  $drahtData
     * @param  array<string, mixed>|null  $plan  importantTimes JSON when level >= 3
     * @return array<string, mixed>
     */
    public static function from(Event $event, array $drahtData, int $level, ?array $plan = null): array
    {
        $data = [
            'event_id' => $event->id,
            'level' => $level,
            'date' => $event->date,
            'days' => $event->days,
            'enddate' => $event->enddate,
            'address' => $drahtData['address'] ?? null,
            'country' => self::nullableString($drahtData['country'] ?? null),
            'contact' => $drahtData['contact'] ?? [],
            'teams' => [
                'lanes' => self::buildTeamLanes($event, $drahtData, $level),
            ],
            'qualification' => self::buildQualification($event, $drahtData),
        ];

        if ($level >= 3 && $plan !== null) {
            $data['plan'] = $plan;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $drahtData
     * @return list<array{program_id: int, name: string, sequence: int, color_hex: string|null, capacity: int, teams: list<array{ref: string|null, name: string, organization: string|null, location: string|null}>}>
     */
    private static function buildTeamLanes(Event $event, array $drahtData, int $level): array
    {
        $drahtByProgram = self::drahtByProgram($drahtData);
        $catalogRows = self::catalogRows($event);

        $lanes = [];
        $halfDays = null;
        foreach ($catalogRows as $catalog) {
            $programId = (int) $catalog->id;
            $rawTeams = $drahtByProgram[$programId]['teams'] ?? [];
            if (! is_array($rawTeams)) {
                continue;
            }

            $teams = $level >= 1 ? self::normalizeTeams($rawTeams) : [];
            if ($teams === []) {
                continue;
            }

            // The half day of a team belongs to the schedule: from the level that shows the times.
            if ($level >= 3 && $programId === \App\Enums\FirstProgram::EXPLORE->value) {
                $halfDays = $halfDays ?? ExploreHalfDays::byRef((int) $event->id, $programId);
                foreach ($teams as &$team) {
                    $group = $team['ref'] !== null ? ($halfDays[$team['ref']] ?? null) : null;
                    if ($group !== null) {
                        $team['group'] = $group === 1 ? 'Vormittag' : 'Nachmittag';
                    }
                }
                unset($team);
            }

            $lanes[] = [
                'program_id' => $programId,
                'name' => (string) ($catalog->display_name ?: $catalog->name),
                'official_name' => (string) ($catalog->official_name ?: $catalog->display_name ?: $catalog->name),
                'sequence' => (int) $catalog->sequence,
                'color_hex' => $catalog->color_hex !== null
                    ? (string) $catalog->color_hex
                    : ProgramCatalog::colorHex((string) $catalog->name),
                'capacity' => max(0, (int) ($drahtByProgram[$programId]['capacity'] ?? 0)),
                'teams' => $teams,
            ];
        }

        usort(
            $lanes,
            fn (array $a, array $b) => ($a['sequence'] <=> $b['sequence']) ?: ($a['program_id'] <=> $b['program_id'])
        );

        return $lanes;
    }

    /**
     * Qualifying spots per program and the competition they lead to, from DRAHT scheduledata.
     *
     * @param  array<string, mixed>  $drahtData
     * @return list<array{program_id: int, name: string, color_hex: string|null, spots: int|null, qualifies_to: array{name: string, name_en: string|null}|null}>
     */
    private static function buildQualification(Event $event, array $drahtData): array
    {
        $drahtByProgram = self::drahtByProgram($drahtData);
        $rows = [];
        foreach (self::catalogRows($event) as $catalog) {
            $programId = (int) $catalog->id;
            $schedule = $drahtByProgram[$programId]['scheduledata'] ?? null;
            if (! is_array($schedule)) {
                continue;
            }

            $spots = (int) ($schedule['quali_spots'] ?? 0);
            $target = $schedule['qualifies_to'] ?? null;
            $targetName = is_array($target) ? self::nullableString($target['name'] ?? null) : null;
            if ($spots <= 0 && $targetName === null) {
                continue;
            }

            $rows[] = [
                'program_id' => $programId,
                'name' => (string) ($catalog->display_name ?: $catalog->name),
                'color_hex' => $catalog->color_hex !== null
                    ? (string) $catalog->color_hex
                    : ProgramCatalog::colorHex((string) $catalog->name),
                'spots' => $spots > 0 ? $spots : null,
                'qualifies_to' => $targetName === null ? null : [
                    'name' => $targetName,
                    'name_en' => self::nullableString($target['name_en'] ?? null),
                ],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $drahtData
     * @return array<int, array<string, mixed>>
     */
    private static function drahtByProgram(array $drahtData): array
    {
        $byProgram = [];
        foreach ($drahtData['programs'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $firstProgram = (int) ($row['first_program'] ?? 0);
            if ($firstProgram > 0) {
                $byProgram[$firstProgram] = $row;
            }
        }

        return $byProgram;
    }

    /**
     * The event's programs from the catalog, in display order.
     */
    private static function catalogRows(Event $event): \Illuminate\Support\Collection
    {
        $event->loadMissing('programs');

        // The relation is in catalog order and brings the catalog row along, so no extra query per event.
        return $event->programs
            ->map(fn (EventProgram $row) => $row->firstProgram)
            ->filter(fn (?FirstProgram $program) => $program !== null && (int) $program->id > 0)
            ->values();
    }

    /**
     * @return list<array{ref: string|null, name: string, organization: string|null, location: string|null}>
     */
    private static function normalizeTeams(array $rawTeams): array
    {
        $teams = [];
        foreach (array_values($rawTeams) as $team) {
            if (! is_array($team)) {
                continue;
            }
            $name = trim((string) ($team['name'] ?? ''));
            $ref = $team['ref'] ?? $team['number'] ?? $team['team_number_hot'] ?? null;
            $ref = $ref === null || $ref === '' ? null : (string) $ref;
            if ($ref === null && $name === '') {
                continue;
            }
            $teams[] = [
                'ref' => $ref,
                'name' => $name,
                'organization' => self::nullableString($team['organization'] ?? null),
                'location' => self::nullableString($team['location'] ?? null),
            ];
        }

        return $teams;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
