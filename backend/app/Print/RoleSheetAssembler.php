<?php

declare(strict_types=1);

namespace App\Print;

use App\Services\PracticeTables;
use App\Services\PublicPlanService;
use App\Support\StagePresentationBlock;

final class RoleSheetAssembler
{
    public function __construct(
        private PublicPlanService $publicPlan,
        private PracticeTables $practiceTables,
    ) {}

    /**
     * @param  list<int>  $roleIds
     * @return array{
     *     title_short: string,
     *     title_long: string,
     *     sections: list<array{
     *         subject: string,
     *         noshow: bool,
     *         color_hex: string,
     *         logo_stem: ?string,
     *         ablauf: list<array{start:string,end:string,room:string,action:string,strike:list<string>,italic:list<string>}>,
     *         zusaetzlich?: list<array{start:string,end:string,room:string,action:string,strike:list<string>,italic:list<string>}>,
     *         hinweise?: list<array{room:string,hint:string,inaccessible:bool}>,
     *         vorbereitungsbereich?: string,
     *         uebungstische?: array{label:string,rooms:string}
     *     }>
     * }
     */
    public function assemble(int $planId, array $roleIds): array
    {
        $payload = $this->publicPlan->getRoles($planId);
        $wanted = [];
        foreach ($roleIds as $id) {
            $wanted[(int) $id] = true;
        }

        $practice = $this->practiceTables->roomsByProgram($planId);
        $sections = [];
        foreach (RoleSheetCatalog::filterRoles($payload['roles'] ?? []) as $role) {
            $roleId = (int) ($role['id'] ?? 0);
            if (! isset($wanted[$roleId])) {
                continue;
            }
            foreach ($role['options'] ?? [] as $option) {
                $section = $this->sectionForOption($planId, $role, $option, $practice);
                if ($section !== null) {
                    $sections[] = $section;
                }
            }
        }

        $titleShort = (string) ($payload['title_short'] ?? '');
        $titleLong = (string) ($payload['title_long'] ?? $payload['event_name'] ?? $titleShort);

        return [
            'title_short' => $titleShort,
            'title_long' => $titleLong,
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string, mixed>  $role
     * @param  array<string, mixed>  $option
     * @param  array<int, array{label:string,rooms:list<object|null>}>  $practice
     * @return array<string, mixed>|null
     */
    private function sectionForOption(int $planId, array $role, array $option, array $practice): ?array
    {
        $parameter = $option['parameter'] ?? $role['differentiation_parameter'] ?? null;
        $parameter = $parameter !== null && $parameter !== '' ? (string) $parameter : '';
        $value = $option['value'] ?? null;
        $selfTeam = $parameter === 'team' && $value !== null && $value !== '' ? (int) $value : null;
        $selfTable = $parameter === 'table' && $value !== null && $value !== '' ? (int) $value : null;
        $roleName = (string) ($role['name'] ?? '');
        $programId = isset($role['first_program']) && $role['first_program'] !== null
            ? (int) $role['first_program']
            : null;

        $query = [
            'expired' => 'yes',
            'role' => (int) $role['id'],
        ];
        if ($parameter !== '' && $value !== null && in_array($parameter, ['team', 'lane', 'table'], true)) {
            $query[$parameter] = (int) $value;
        }

        $schedule = $this->publicPlan->getSchedule($planId, $query);
        $ablauf = [];
        $extra = [];
        $hints = [];
        foreach ($schedule['groups'] ?? [] as $group) {
            foreach (StagePresentationBlock::mergeActivities($group['activities'] ?? []) as $activity) {
                if (! is_array($activity)) {
                    continue;
                }
                $activity['group_name'] = trim((string) ($group['group_meta']['name'] ?? ''));
                $row = $this->row($activity, $roleName, $parameter, $selfTeam, $selfTable, $programId, $option);
                if ($row === null) {
                    continue;
                }
                self::rememberHint($hints, $activity);
                if (self::isFreeBlock($activity)) {
                    $extra[] = $row;
                } else {
                    $ablauf[] = $row;
                }
            }
        }

        if ($ablauf === []) {
            return null;
        }

        $section = [
            'subject' => self::subject($roleName, $role, $option),
            'noshow' => (bool) ($option['noshow'] ?? false),
            'color_hex' => self::barColor($role),
            'logo_stem' => isset($role['logo_stem']) && $role['logo_stem'] !== ''
                ? (string) $role['logo_stem']
                : null,
            'ablauf' => $ablauf,
        ];
        if ($parameter === 'team') {
            $prep = self::teamPrepRoom($option);
            if ($prep !== null) {
                self::rememberRoom($hints, $prep['name'], $prep['navigation'] ?? null, $prep['accessible'] ?? true);
                $section['vorbereitungsbereich'] = $prep['name'];
            }
            $practiceRooms = array_filter($practice[$programId ?? 0]['rooms'] ?? []);
            foreach ($practiceRooms as $room) {
                self::rememberRoom($hints, (string) $room->name, $room->navigation, (bool) ($room->accessible ?? true));
            }
            if ($practiceRooms !== []) {
                $section['uebungstische'] = [
                    'label' => $practice[$programId]['label'],
                    'rooms' => implode(', ', array_column($practiceRooms, 'name')),
                ];
            }
        }
        if ($extra !== []) {
            $section['zusaetzlich'] = $extra;
        }
        if ($hints !== []) {
            uksort($hints, strcasecmp(...));
            $section['hinweise'] = array_values($hints);
        }

        return $section;
    }

    /**
     * @param  array<string, mixed>  $role
     */
    private static function barColor(array $role): string
    {
        $program = $role['first_program'] ?? null;
        if ($program !== null && $program !== '' && (int) $program > 0) {
            $hex = ltrim((string) ($role['color_hex'] ?? ''), '#');

            return $hex !== '' ? $hex : EventPrintPdf::HOT_ORANGE;
        }

        return EventPrintPdf::HOT_ORANGE;
    }

    /**
     * @param  array<string, mixed>  $role
     * @param  array<string, mixed>  $option
     */
    private static function subject(string $roleName, array $role, array $option): string
    {
        $optionLabel = trim((string) ($option['label'] ?? ''));
        if ($roleName === 'Robot-Checker:in' && $optionLabel !== '') {
            return 'Robot-Check für '.$optionLabel;
        }
        // Two Explore groups: the judge groups say whether they work in the morning or in the afternoon
        $section = trim((string) ($option['section'] ?? ''));
        $suffix = ($option['parameter'] ?? '') === 'lane' && $section !== '' && ! str_contains($optionLabel, $section)
            ? ' ('.$section.')'
            : '';
        if (trim((string) ($role['group_label'] ?? '')) !== '') {
            return ($optionLabel !== '' ? $optionLabel : $roleName).$suffix;
        }

        return ($optionLabel !== '' ? $roleName.': '.$optionLabel : $roleName).$suffix;
    }

    /**
     * @param  array<string, mixed>  $activity
     * @param  array<string, mixed>  $option
     * @return array{start:string,end:string,room:string,action:string,strike:list<string>,italic:list<string>}|null
     */
    private function row(
        array $activity,
        string $roleName,
        string $roleParam,
        ?int $selfTeam,
        ?int $selfTable,
        ?int $programId,
        array $option,
    ): ?array {
        $action = RoleSheetCells::action($activity, $roleName, $roleParam, $selfTeam, $selfTable);
        if (! empty($action['omit'])) {
            return null;
        }
        $strike = $action['strike'];
        if (! empty($option['noshow'])) {
            $label = trim((string) ($option['label'] ?? ''));
            if ($label !== '' && ! in_array($label, $strike, true)) {
                $strike[] = $label;
            }
        }

        return [
            'day' => DayLabel::dayOf($activity['start_time'] ?? null),
            'start' => self::clock($activity['start_time'] ?? null),
            'end' => self::clock($activity['end_time'] ?? null),
            'room' => RoleSheetCells::room($activity, $roleParam, $selfTeam, $selfTable, $programId),
            'action' => $action['text'],
            'strike' => $strike,
            'italic' => $action['italic'] ?? [],
            'volunteer' => array_values(array_unique([...RoleSheetCells::volunteerLabels($activity), ...($action['volunteer'] ?? [])])),
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function isFreeBlock(array $activity): bool
    {
        return ($activity['extra_block_type'] ?? null) === 'free';
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function rememberHint(array &$hints, array $activity): void
    {
        $room = is_array($activity['room'] ?? null) ? $activity['room'] : [];
        self::rememberRoom(
            $hints,
            (string) ($room['room_name'] ?? $room['name'] ?? ''),
            $room['navigation'] ?? null,
            $room['accessible'] ?? true,
        );
    }

    /**
     * @param  array<string, mixed>  $option
     * @return array{name:string,navigation:?string,accessible?:bool}|null
     */
    private static function teamPrepRoom(array $option): ?array
    {
        $room = $option['room'] ?? null;
        if (! is_array($room)) {
            return null;
        }
        $name = trim((string) ($room['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $nav = trim((string) ($room['navigation'] ?? ''));

        return [
            'name' => $name,
            'navigation' => $nav !== '' ? $nav : null,
            'accessible' => ($room['accessible'] ?? true) !== false,
        ];
    }

    /**
     * @param  array<string, array{room:string,hint:string,inaccessible:bool}>  $hints
     */
    private static function rememberRoom(array &$hints, string $name, mixed $navigation, mixed $accessible): void
    {
        $name = trim($name);
        $hint = trim((string) $navigation);
        $isAccessible = $accessible !== false;
        if ($name === '' || ($hint === '' && $isAccessible)) {
            return;
        }
        $hints[$name] = ['room' => $name, 'hint' => $hint, 'inaccessible' => ! $isAccessible];
    }

    private static function clock(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }
        if (preg_match('/(\d{1,2}:\d{2})/', $value, $match)) {
            $parts = explode(':', $match[1]);

            return sprintf('%02d:%02d', (int) $parts[0], (int) $parts[1]);
        }

        return '';
    }
}
