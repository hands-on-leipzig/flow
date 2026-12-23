<?php

namespace App\Support;

use App\Models\EventTeamPhotoConsent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fotoerlaubnis per person: team members and coaches of a team, stored in FLOW.
 *
 * DRAHT has no ids for team members or manual co-coaches, so a person is identified by a key:
 *   team member  p:<firstname>|<lastname>|<birthday Y-m-d>
 *   coach        c:<email>, or c:<firstname>|<lastname> without an e-mail
 * (lower case, single spaces).
 *
 * Renames are followed through a snapshot of the last roster FLOW saw (see reconcile()). A consent
 * is only ever moved to a person that is clearly the same one. Otherwise it stays as an orphan
 * that the regional partner can assign or delete, and the person is open again. Asking twice is
 * fine, a consent on the wrong child is not.
 *
 * Status: granted | denied; no row means open. Source: coach (JOIN), rp (FLOW), import (old DRAHT
 * answer), document (reserved for an uploaded consent form).
 */
final class TeamPhotoConsents
{
    public const STATUSES = ['granted', 'denied'];

    public const SOURCE_COACH = 'coach';

    public const SOURCE_RP = 'rp';

    public const SOURCE_IMPORT = 'import';

    public const SOURCE_DOCUMENT = 'document';

    private const CONSENT_TABLE = 'event_team_photo_consent';

    private const SNAPSHOT_TABLE = 'event_team_roster_snapshot';

    /**
     * People of one DRAHT team entry (from /handson/flow/{event}/people), team members first.
     *
     * @param  array<string, mixed>  $teamData
     * @return list<array{kind: string, key: string, role: string, firstname: string, name: string, birthday: ?string, email: string, label: string, legacy_photo: string, legacy_meal: string}>
     */
    public static function personsFromTeamData(array $teamData): array
    {
        $persons = [];
        foreach (TeamPlayers::serializeList($teamData['players'] ?? null) as $player) {
            if ($player['firstname'] === '' && $player['name'] === '' && $player['birthday'] === null) {
                continue;
            }
            $persons[] = [
                'kind' => 'player',
                'key' => self::playerKey($player['firstname'], $player['name'], $player['birthday']),
                'role' => 'player',
                'firstname' => $player['firstname'],
                'name' => $player['name'],
                'birthday' => $player['birthday'],
                'email' => '',
                'label' => self::label($player['firstname'], $player['name'], ''),
                'legacy_photo' => $player['photo'],
                'legacy_meal' => $player['meal'],
            ];
        }

        $coaches = is_array($teamData['coaches'] ?? null) ? $teamData['coaches'] : [];
        $index = 0;
        foreach ($coaches as $coach) {
            $role = $index === 0 ? 'coach' : 'co_coach';
            $index++;
            if (! is_array($coach)) {
                continue;
            }
            $firstname = trim((string) ($coach['firstname'] ?? ''));
            $name = trim((string) ($coach['name'] ?? ''));
            $email = trim((string) ($coach['email'] ?? ''));
            if ($firstname === '' && $name === '' && $email === '') {
                continue;
            }
            $persons[] = [
                'kind' => 'coach',
                'key' => self::coachKey($firstname, $name, $email),
                'role' => $role,
                'firstname' => $firstname,
                'name' => $name,
                'birthday' => null,
                'email' => $email,
                'label' => self::label($firstname, $name, $email),
                'legacy_photo' => '',
                'legacy_meal' => '',
            ];
        }

        // Two identical rows (same name and birthday) cannot be told apart; the first one wins.
        $seen = [];

        return array_values(array_filter($persons, function (array $person) use (&$seen) {
            if (isset($seen[$person['key']])) {
                return false;
            }
            $seen[$person['key']] = true;

            return true;
        }));
    }

    public static function playerKey(string $firstname, string $name, ?string $birthday): string
    {
        return 'p:'.self::norm($firstname).'|'.self::norm($name).'|'.($birthday ?? '');
    }

    public static function coachKey(string $firstname, string $name, string $email): string
    {
        $email = self::norm($email);

        return $email !== '' ? 'c:'.$email : 'c:'.self::norm($firstname).'|'.self::norm($name);
    }

    /**
     * Follow roster changes for the teams of one event and return each team's people with consent.
     *
     * @param  array<int, list<array<string, mixed>>>  $personsByTeamId  from personsFromTeamData()
     * @return array<int, array{persons: list<array<string, mixed>>, orphans: list<array<string, mixed>>, answered: int, buckets: array{unknown: int, yes: int, no: int}}>
     */
    public static function syncTeams(int $eventId, array $personsByTeamId): array
    {
        if ($personsByTeamId === []) {
            return [];
        }
        if (! self::available()) {
            $result = [];
            foreach ($personsByTeamId as $teamId => $persons) {
                $result[$teamId] = self::withConsent($persons, collect());
            }

            return $result;
        }

        $teamIds = array_keys($personsByTeamId);
        $snapshots = DB::table(self::SNAPSHOT_TABLE)->whereIn('team', $teamIds)->get()->keyBy('team');
        foreach ($personsByTeamId as $teamId => $persons) {
            self::reconcile($teamId, $eventId, $persons, $snapshots->get($teamId));
        }

        $rows = EventTeamPhotoConsent::query()->whereIn('team', $teamIds)->get()->groupBy('team');
        $result = [];
        foreach ($personsByTeamId as $teamId => $persons) {
            $result[$teamId] = self::withConsent($persons, $rows->get($teamId, collect())->keyBy('person_key'));
        }

        return $result;
    }

    /**
     * People of one team with consent, after following roster changes.
     *
     * @param  list<array<string, mixed>>  $persons
     * @return array{persons: list<array<string, mixed>>, orphans: list<array<string, mixed>>, answered: int, buckets: array{unknown: int, yes: int, no: int}}
     */
    public static function syncTeam(int $teamId, int $eventId, array $persons): array
    {
        return self::syncTeams($eventId, [$teamId => $persons])[$teamId];
    }

    /**
     * Set or clear (status null) the consent of one person.
     *
     * @param  array<string, mixed>  $person  from personsFromTeamData()
     */
    public static function set(int $teamId, array $person, ?string $status, string $source, ?string $by): void
    {
        if ($status === null) {
            EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $person['key'])->delete();

            return;
        }
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Ungültige Fotoerlaubnis.');
        }

        EventTeamPhotoConsent::query()->updateOrCreate(
            ['team' => $teamId, 'person_key' => $person['key']],
            [
                'person_kind' => $person['kind'],
                'person_label' => mb_substr((string) $person['label'], 0, 255),
                'status' => $status,
                'source' => $source,
                'updated_by' => $by !== null ? mb_substr($by, 0, 255) : null,
            ],
        );
    }

    /**
     * Give a consent that matches nobody (orphan) to a person of the team who has none yet.
     *
     * @param  array<string, mixed>  $person
     */
    public static function assignOrphan(int $teamId, string $orphanKey, array $person, ?string $by): void
    {
        $orphan = EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $orphanKey)->first();
        if (! $orphan) {
            throw new \InvalidArgumentException('Diese Fotoerlaubnis gibt es nicht mehr.');
        }
        if (EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $person['key'])->exists()) {
            throw new \InvalidArgumentException('Für diese Person ist schon eine Fotoerlaubnis erfasst.');
        }

        $orphan->forceFill([
            'person_key' => $person['key'],
            'person_kind' => $person['kind'],
            'person_label' => mb_substr((string) $person['label'], 0, 255),
            'updated_by' => $by !== null ? mb_substr($by, 0, 255) : $orphan->updated_by,
        ])->save();
    }

    public static function deleteOrphan(int $teamId, string $orphanKey): void
    {
        EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $orphanKey)->delete();
    }

    /**
     * @return array{status: string, source: string, has_document: bool, updated_at: ?string}|null
     */
    public static function serializeConsent(?EventTeamPhotoConsent $row): ?array
    {
        if (! $row) {
            return null;
        }

        return [
            'status' => (string) $row->status,
            'source' => (string) $row->source,
            'has_document' => $row->document !== null,
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Public shape of a person (no legacy fields).
     *
     * @param  array<string, mixed>  $person
     * @return array<string, mixed>
     */
    public static function publicPerson(array $person): array
    {
        return [
            'kind' => $person['kind'],
            'key' => $person['key'],
            'role' => $person['role'],
            'firstname' => $person['firstname'],
            'name' => $person['name'],
            'birthday' => $person['birthday'],
            'label' => $person['label'],
            'photo_consent' => $person['photo_consent'] ?? null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $persons
     * @param  Collection<string, EventTeamPhotoConsent>  $rowsByKey
     * @return array{persons: list<array<string, mixed>>, orphans: list<array<string, mixed>>, answered: int, buckets: array{unknown: int, yes: int, no: int}}
     */
    private static function withConsent(array $persons, Collection $rowsByKey): array
    {
        $out = [];
        $keys = [];
        $yes = 0;
        $no = 0;
        foreach ($persons as $person) {
            $keys[$person['key']] = true;
            $row = $rowsByKey->get($person['key']);
            if ($row?->status === 'granted') {
                $yes++;
            } elseif ($row?->status === 'denied') {
                $no++;
            }
            $out[] = $person + ['photo_consent' => self::serializeConsent($row)];
        }

        $orphans = [];
        foreach ($rowsByKey as $key => $row) {
            if (isset($keys[$key])) {
                continue;
            }
            $orphans[] = [
                'key' => (string) $key,
                'kind' => (string) $row->person_kind,
                'label' => (string) $row->person_label,
                'photo_consent' => self::serializeConsent($row),
            ];
        }

        return [
            'persons' => $out,
            'orphans' => $orphans,
            'answered' => $yes + $no,
            'buckets' => ['unknown' => max(0, count($persons) - $yes - $no), 'yes' => $yes, 'no' => $no],
        ];
    }

    /**
     * Compare the team's people with the last snapshot and move or drop consents accordingly.
     * The first time a team is seen, answers that were kept in DRAHT are taken over.
     *
     * @param  list<array<string, mixed>>  $persons
     */
    private static function reconcile(int $teamId, int $eventId, array $persons, ?object $snapshot): void
    {
        $current = array_map(fn (array $p) => [
            'kind' => $p['kind'],
            'key' => $p['key'],
            'firstname' => $p['firstname'],
            'name' => $p['name'],
            'birthday' => $p['birthday'],
            'email' => $p['email'],
        ], $persons);

        if ($snapshot === null) {
            DB::transaction(function () use ($teamId, $eventId, $persons, $current) {
                self::importLegacyAnswers($teamId, $eventId, $persons);
                self::storeSnapshot($teamId, $current, true);
            });

            return;
        }

        $previous = json_decode((string) $snapshot->persons, true);
        $previous = is_array($previous) ? $previous : [];
        if (array_column($previous, 'key') === array_column($current, 'key')) {
            return;
        }

        DB::transaction(function () use ($teamId, $previous, $current) {
            foreach (['player', 'coach'] as $kind) {
                self::followKind(
                    $teamId,
                    array_values(array_filter($previous, fn ($p) => ($p['kind'] ?? '') === $kind)),
                    array_values(array_filter($current, fn ($p) => $p['kind'] === $kind)),
                );
            }
            self::storeSnapshot($teamId, $current, false);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $previous
     * @param  list<array<string, mixed>>  $current
     */
    private static function followKind(int $teamId, array $previous, array $current): void
    {
        $previousKeys = array_flip(array_column($previous, 'key'));
        $currentKeys = array_flip(array_column($current, 'key'));
        $gone = [];
        foreach ($previous as $person) {
            if (! isset($currentKeys[$person['key']])) {
                $gone[$person['key']] = $person;
            }
        }
        if ($gone === []) {
            return;
        }

        // A rename edits one row in place: same position, the row is new, and the person is
        // recognisably the same. Anything else (add + remove, reorder) is not followed.
        if (count($previous) === count($current)) {
            foreach ($previous as $index => $before) {
                $after = $current[$index];
                if (! isset($gone[$before['key']]) || isset($previousKeys[$after['key']])) {
                    continue;
                }
                if (! self::samePerson($before, $after)) {
                    continue;
                }
                self::moveConsent($teamId, $before['key'], $after);
            }
        }
        // Consents of people that are gone stay as orphans (see withConsent()).
    }

    /**
     * Same person after an edit: at least one non-empty field unchanged
     * (first name, last name, birthday; e-mail for coaches).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function samePerson(array $before, array $after): bool
    {
        foreach (['firstname', 'name', 'birthday', 'email'] as $field) {
            $a = self::norm((string) ($before[$field] ?? ''));
            $b = self::norm((string) ($after[$field] ?? ''));
            if ($a !== '' && $a === $b) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private static function moveConsent(int $teamId, string $fromKey, array $after): void
    {
        $row = EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $fromKey)->first();
        // If the renamed person already has a consent, the old one stays as an orphan.
        if (! $row || EventTeamPhotoConsent::query()->where('team', $teamId)->where('person_key', $after['key'])->exists()) {
            return;
        }
        $row->forceFill([
            'person_key' => $after['key'],
            'person_label' => mb_substr(self::label((string) $after['firstname'], (string) $after['name'], (string) $after['email']), 0, 255),
        ])->save();
    }

    /**
     * Photo and meal answers that JOIN and FLOW used to write into DRAHT, per team member.
     * Photo becomes a consent (source import); meals become the team's meal counts, if the team
     * has none yet.
     *
     * @param  list<array<string, mixed>>  $persons
     */
    private static function importLegacyAnswers(int $teamId, int $eventId, array $persons): void
    {
        $existing = EventTeamPhotoConsent::query()->where('team', $teamId)->pluck('person_key')->flip();
        $meals = [];
        foreach ($persons as $person) {
            $photo = (string) ($person['legacy_photo'] ?? '');
            if (in_array($photo, ['yes', 'no'], true) && ! $existing->has($person['key'])) {
                self::set($teamId, $person, $photo === 'yes' ? 'granted' : 'denied', self::SOURCE_IMPORT, null);
            }
            $meal = (string) ($person['legacy_meal'] ?? '');
            if ($meal !== '') {
                $meals[$meal] = ($meals[$meal] ?? 0) + 1;
            }
        }

        if ($meals === [] || ! Schema::hasTable('event_team_meal_count') || TeamMealCounts::isTouched($teamId)) {
            return;
        }
        $options = VolunteerMealOptions::optionsForEvent($eventId);
        if ($options->isEmpty()) {
            return;
        }
        $counts = [];
        foreach ($options as $option) {
            $counts[$option->value] = (int) ($meals[$option->value] ?? 0);
        }
        if (array_sum($counts) > 0) {
            TeamMealCounts::replaceForTeam($teamId, $eventId, $counts);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $current
     */
    private static function storeSnapshot(int $teamId, array $current, bool $insert): void
    {
        $values = ['persons' => json_encode($current, JSON_UNESCAPED_UNICODE), 'updated_at' => now()];
        if ($insert) {
            DB::table(self::SNAPSHOT_TABLE)->insertOrIgnore(['team' => $teamId] + $values);

            return;
        }
        DB::table(self::SNAPSHOT_TABLE)->where('team', $teamId)->update($values);
    }

    private static function available(): bool
    {
        return Schema::hasTable(self::CONSENT_TABLE) && Schema::hasTable(self::SNAPSHOT_TABLE);
    }

    private static function label(string $firstname, string $name, string $email): string
    {
        $label = trim($firstname.' '.$name);

        return $label !== '' ? $label : $email;
    }

    private static function norm(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }
}
