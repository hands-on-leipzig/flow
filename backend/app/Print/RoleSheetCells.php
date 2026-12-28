<?php

declare(strict_types=1);

namespace App\Print;

use App\Services\VolunteerTeams;
use App\Support\TableFieldLabels;

final class RoleSheetCells
{
    public const VOLUNTEER = 'Freiwilliges Team ohne Wertung';

    public const UNASSIGNED = 'Noch nicht angemeldet';

    /** @var list<string> */
    private const MATCH_CODES = ['r_match', 'f8_r_match'];

    /** @var list<string> */
    private const JUDGING_WITH_TEAM_CODES = ['j_with_team', 'e_with_team', 'f8_j_with_team', 'lc_with_team'];

    private const ROBOT_CHECK_CODE = 'r_check';

    private const ALLIANCE_CODE = 'f8_r_alliance';

    public static function hotLabel(?string $name, mixed $hot): string
    {
        $name = trim((string) $name);
        if ($hot === null || $hot === '') {
            return $name;
        }

        return sprintf('%s (%04d)', $name, (int) $hot);
    }

    public static function pair(string $left, string $right): string
    {
        return $left.' – '.$right;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    public static function isMatch(array $activity): bool
    {
        return in_array(self::code($activity), self::MATCH_CODES, true);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    public static function isRobotCheck(array $activity): bool
    {
        return self::code($activity) === self::ROBOT_CHECK_CODE;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    public static function isAlliance(array $activity): bool
    {
        return self::code($activity) === self::ALLIANCE_CODE;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    public static function isJudgingWithTeam(array $activity): bool
    {
        return in_array(self::code($activity), self::JUDGING_WITH_TEAM_CODES, true);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    public static function room(array $activity, string $roleParam, ?int $selfTeam, ?int $selfTable, ?int $programId): string
    {
        $physical = trim((string) (
            $activity['room']['room_name']
            ?? $activity['room_name']
            ?? ''
        ));

        $suffix = '';
        if ($roleParam === 'team' && self::isMatch($activity) && $selfTeam !== null) {
            $ownTable = self::ownTableNumber($activity, $selfTeam, $selfTable);
            $program = $programId
                ?? self::intOrNull($activity['meta']['first_program_id'] ?? null)
                ?? self::intOrNull($activity['activity_first_program_id'] ?? null);
            if ($ownTable !== null && $program !== null && $program > 0) {
                $suffix = TableFieldLabels::effective(
                    $program,
                    $ownTable,
                    self::tableStoredName($activity, $ownTable),
                    self::intOrNull($activity['table_count'] ?? null) ?? 0,
                );
            }
        }

        if ($physical === '' && $suffix === '') {
            return '';
        }
        if ($physical === '') {
            return $suffix;
        }
        if ($suffix === '') {
            return $physical;
        }

        return $physical.', '.$suffix;
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array{text: string, strike: list<string>, italic: list<string>, omit: bool, volunteer?: list<string>}
     */
    public static function action(
        array $activity,
        string $roleName,
        string $roleParam,
        ?int $selfTeam,
        ?int $selfTable,
    ): array {
        if ($roleParam === 'team' && self::isMatch($activity) && self::bothTeamsUnset($activity)) {
            return ['text' => '', 'strike' => [], 'italic' => [], 'omit' => true];
        }

        $atd = self::activityName($activity);
        $extra = '';
        $useAtd = true;
        $italic = [];
        $volunteerOwn = [];

        if ($roleName === 'Schiedsrichter:in' && $roleParam === 'table') {
            if (self::isMatch($activity)) {
                $useAtd = false;
                if (self::bothTeamsUnset($activity)) {
                    $text = self::groupName($activity);
                    if ($text === '') {
                        $text = $atd;
                    }

                    return ['text' => $text, 'strike' => [], 'italic' => [], 'omit' => false];
                }
                $own = self::ownSide($activity, $selfTeam, $selfTable);
                $opp = self::opponentSide($activity, $selfTeam, $selfTable);
                $oppLabel = self::teamLabel($opp['name'], $opp['number'], $opp['hot'], true);
                $extra = self::pair(
                    self::teamLabel($own['name'], $own['number'], $own['hot'], true),
                    $oppLabel,
                );
                if ($oppLabel !== '') {
                    $italic[] = $oppLabel;
                }
            }
        } else {
            $extra = self::actionExtra($activity, $roleName, $roleParam, $selfTeam, $selfTable);
            if ($roleParam === 'team' && (self::isMatch($activity) || self::isAlliance($activity)) && $extra !== '') {
                $italic[] = $extra;
            }
            // The plan of the volunteer team itself: the match it plays without scoring says so
            if ($roleParam === 'team' && $selfTeam !== null && self::isOwnVolunteer($activity, $selfTeam)) {
                $extra = $extra === '' ? trim(VolunteerTeams::SUFFIX) : $extra.VolunteerTeams::SUFFIX;
                $volunteerOwn[] = $extra;
            }
        }

        $text = $useAtd ? self::combineAction($atd, $extra) : $extra;

        return [
            'text' => $text,
            'strike' => self::strikeNames($activity, $text),
            'italic' => $italic,
            'volunteer' => $volunteerOwn,
            'omit' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function activityName(array $activity): string
    {
        $name = trim((string) ($activity['activity_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        return trim((string) ($activity['meta']['name'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function groupName(array $activity): string
    {
        $name = trim((string) ($activity['group_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $meta = $activity['group_meta'] ?? null;
        if (is_array($meta)) {
            return trim((string) ($meta['name'] ?? ''));
        }

        return trim((string) ($activity['activity_type_name'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function bothTeamsUnset(array $activity): bool
    {
        return ! self::sideHasTeam($activity, 1) && ! self::sideHasTeam($activity, 2);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function sideHasTeam(array $activity, int $which): bool
    {
        $number = $which === 2
            ? ($activity['table_2_team'] ?? null)
            : ($activity['table_1_team'] ?? null);
        $name = $which === 2
            ? trim((string) ($activity['table_2_team_name'] ?? ''))
            : trim((string) ($activity['table_1_team_name'] ?? ''));
        if ($name !== '') {
            return true;
        }
        if ($number === null || $number === '') {
            return false;
        }

        return true;
    }

    private static function combineAction(string $name, string $extra): string
    {
        $name = trim($name);
        $extra = trim($extra);
        if ($name === '') {
            return $extra;
        }
        if ($extra === '') {
            return $name;
        }

        return $name.', '.$extra;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function actionExtra(
        array $activity,
        string $roleName,
        string $roleParam,
        ?int $selfTeam,
        ?int $selfTable,
    ): string {
        if ($roleParam === 'lane' && self::isJudgingWithTeam($activity)) {
            return self::teamLabel(
                self::stringOrNull($activity['team_name'] ?? $activity['jury_team_name'] ?? null),
                $activity['team'] ?? $activity['jury_team'] ?? null,
                $activity['jury_team_number_hot'] ?? $activity['team_number_hot'] ?? null,
                true,
            );
        }

        if ($roleParam === 'team' && (self::isMatch($activity) || self::isAlliance($activity))) {
            $opp = self::opponentSide($activity, $selfTeam, $selfTable);

            return self::teamLabel($opp['name'], $opp['number']);
        }

        if ($roleName === 'Robot-Checker:in') {
            $own = self::ownSide($activity, $selfTeam, $selfTable);

            return self::teamLabel($own['name'], $own['number'], $own['hot'], true);
        }

        if ($roleName === 'Betreuer:in Allianz-Gespräche') {
            $own = self::ownSide($activity, $selfTeam, $selfTable);
            $opp = self::opponentSide($activity, $selfTeam, $selfTable);

            return self::pair(
                self::teamLabel($own['name'], $own['number'], $own['hot'], true),
                self::teamLabel($opp['name'], $opp['number'], $opp['hot'], true),
            );
        }

        if ($roleName === 'Moderator:in' && self::isMatch($activity)) {
            return self::pair(
                self::teamLabel(
                    self::stringOrNull($activity['table_1_team_name'] ?? null),
                    $activity['table_1_team'] ?? null,
                ),
                self::teamLabel(
                    self::stringOrNull($activity['table_2_team_name'] ?? null),
                    $activity['table_2_team'] ?? null,
                ),
            );
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return list<string>
     */
    private static function strikeNames(array $activity, string $text): array
    {
        $candidates = [];
        if (self::isTruthy($activity['jury_team_noshow'] ?? false)) {
            $candidates[] = self::teamLabel(
                self::stringOrNull($activity['team_name'] ?? $activity['jury_team_name'] ?? null),
                $activity['team'] ?? $activity['jury_team'] ?? null,
                $activity['jury_team_number_hot'] ?? $activity['team_number_hot'] ?? null,
                true,
            );
        }
        if (self::isTruthy($activity['table_1_team_noshow'] ?? false)) {
            $candidates[] = self::teamLabel(
                self::stringOrNull($activity['table_1_team_name'] ?? null),
                $activity['table_1_team'] ?? null,
                $activity['table_1_team_number_hot'] ?? null,
                true,
            );
            $candidates[] = self::teamLabel(
                self::stringOrNull($activity['table_1_team_name'] ?? null),
                $activity['table_1_team'] ?? null,
            );
        }
        if (self::isTruthy($activity['table_2_team_noshow'] ?? false)) {
            $candidates[] = self::teamLabel(
                self::stringOrNull($activity['table_2_team_name'] ?? null),
                $activity['table_2_team'] ?? null,
                $activity['table_2_team_number_hot'] ?? null,
                true,
            );
            $candidates[] = self::teamLabel(
                self::stringOrNull($activity['table_2_team_name'] ?? null),
                $activity['table_2_team'] ?? null,
            );
        }

        $strike = [];
        foreach ($candidates as $name) {
            if ($name !== '' && $name !== self::VOLUNTEER && str_contains($text, $name) && ! in_array($name, $strike, true)) {
                $strike[] = $name;
            }
        }

        usort($strike, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $kept = [];
        foreach ($strike as $name) {
            foreach ($kept as $longer) {
                if (str_contains($longer, $name)) {
                    continue 2;
                }
            }
            $kept[] = $name;
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array{name: ?string, hot: mixed, number: ?int}
     */
    private static function ownSide(array $activity, ?int $selfTeam, ?int $selfTable): array
    {
        $which = self::ownWhich($activity, $selfTeam, $selfTable);
        if ($which === 2) {
            return [
                'name' => self::stringOrNull($activity['table_2_team_name'] ?? null),
                'hot' => $activity['table_2_team_number_hot'] ?? null,
                'number' => self::intOrNull($activity['table_2_team'] ?? null),
            ];
        }

        return [
            'name' => self::stringOrNull($activity['table_1_team_name'] ?? null),
            'hot' => $activity['table_1_team_number_hot'] ?? null,
            'number' => self::intOrNull($activity['table_1_team'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array{name: ?string, hot: mixed, number: ?int}
     */
    private static function opponentSide(array $activity, ?int $selfTeam, ?int $selfTable): array
    {
        $which = self::ownWhich($activity, $selfTeam, $selfTable);
        if ($which === 2) {
            return [
                'name' => self::stringOrNull($activity['table_1_team_name'] ?? null),
                'hot' => $activity['table_1_team_number_hot'] ?? null,
                'number' => self::intOrNull($activity['table_1_team'] ?? null),
            ];
        }

        return [
            'name' => self::stringOrNull($activity['table_2_team_name'] ?? null),
            'hot' => $activity['table_2_team_number_hot'] ?? null,
            'number' => self::intOrNull($activity['table_2_team'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function ownWhich(array $activity, ?int $selfTeam, ?int $selfTable): int
    {
        if ($selfTable !== null) {
            if (self::intOrNull($activity['table_1'] ?? null) === $selfTable) {
                return 1;
            }
            if (self::intOrNull($activity['table_2'] ?? null) === $selfTable) {
                return 2;
            }
        }
        if ($selfTeam !== null) {
            if (self::intOrNull($activity['table_1_team'] ?? null) === $selfTeam) {
                return 1;
            }
            if (self::intOrNull($activity['table_2_team'] ?? null) === $selfTeam) {
                return 2;
            }
        }

        return 1;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function ownTableNumber(array $activity, ?int $selfTeam, ?int $selfTable): ?int
    {
        if ($selfTeam !== null) {
            if (self::intOrNull($activity['table_1_team'] ?? null) === $selfTeam) {
                return self::intOrNull($activity['table_1'] ?? null);
            }
            if (self::intOrNull($activity['table_2_team'] ?? null) === $selfTeam) {
                return self::intOrNull($activity['table_2'] ?? null);
            }
        }

        return $selfTable;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function tableStoredName(array $activity, int $tableNumber): ?string
    {
        if (self::intOrNull($activity['table_1'] ?? null) === $tableNumber) {
            return self::stringOrNull($activity['table_1_name'] ?? null);
        }
        if (self::intOrNull($activity['table_2'] ?? null) === $tableNumber) {
            return self::stringOrNull($activity['table_2_name'] ?? null);
        }

        return null;
    }

    /**
     * A match, robot check or alliance talk with a table side that has no team (odd team count; the database
     * keeps 0 there) and no released volunteer team either.
     *
     * @param  array<string, mixed>  $activity
     */
    public static function hasEmptyPlace(array $activity): bool
    {
        if (! in_array((string) ($activity['activity_type_code'] ?? ''), ['r_match', 'f8_r_match', 'r_check', 'f8_r_alliance'], true)) {
            return false;
        }
        foreach ([1, 2] as $side) {
            $table = self::intOrNull($activity["table_{$side}"] ?? null);
            $team = $activity["table_{$side}_team"] ?? null;
            if ($table !== null && $table >= 1 && $team !== null && (int) $team === 0
                && ! self::isTruthy($activity["table_{$side}_volunteer"] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the team of this plan plays the activity as the volunteer team without scoring.
     *
     * @param  array<string, mixed>  $activity
     */
    private static function isOwnVolunteer(array $activity, int $selfTeam): bool
    {
        foreach ([1, 2] as $side) {
            if (self::isTruthy($activity["table_{$side}_volunteer"] ?? false)
                && self::intOrNull($activity["table_{$side}_team"] ?? null) === $selfTeam) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ways the volunteer team without scoring (odd team count) is written in this activity: the plain
     * name and the labels with and without the HOT number. Empty when no side is a released volunteer.
     *
     * @param  array<string, mixed>  $activity
     * @return list<string>
     */
    public static function volunteerLabels(array $activity): array
    {
        $labels = [];
        foreach ([1, 2] as $side) {
            if (! self::isTruthy($activity["table_{$side}_volunteer"] ?? false)) {
                continue;
            }
            $name = self::stringOrNull($activity["table_{$side}_team_name"] ?? null);
            $number = $activity["table_{$side}_team"] ?? null;
            $hot = $activity["table_{$side}_team_number_hot"] ?? null;
            foreach ([trim((string) $name), self::teamLabel($name, $number, $hot, true), self::teamLabel($name, $number)] as $label) {
                if ($label !== '' && ! in_array($label, $labels, true)) {
                    $labels[] = $label;
                }
            }
        }

        return $labels;
    }

    public static function teamLabel(?string $name, mixed $number, mixed $hot = null, bool $withHot = false): string
    {
        $slot = self::intOrNull($number);
        $name = trim((string) $name);
        if ($slot === 0 || ($name === '' && ($slot === null || $slot < 1))) {
            return self::VOLUNTEER;
        }

        if ($name === '') {
            return sprintf('T%02d (%s)', $slot, self::UNASSIGNED);
        }

        return $withHot ? self::hotLabel($name, $hot) : $name;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private static function code(array $activity): string
    {
        return (string) ($activity['activity_type_code'] ?? '');
    }

    private static function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private static function isTruthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }
}
