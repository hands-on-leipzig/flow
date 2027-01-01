<?php

namespace App\Pptx;

use App\Enums\FirstProgram;
use App\Models\Event;
use App\Models\EventVolunteerRoster;
use App\Services\EventTitleService;
use App\Services\ImportantTimesService;
use App\Support\ProgramCatalog;
use App\Support\StaffingAssignmentLabel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The values an event offers to PowerPoint templates, grouped for the placeholder list.
 *
 * Event-wide keys have no prefix ({{Veranstaltung}}). Where programs differ the key
 * starts with the program ({{Challenge.Teams.Anzahl}}). Joint ceremonies use the key
 * without prefix ({{Zeit.Eröffnung}}), separate ones the program key.
 */
final class PptxEventData
{
    private const TEAM_FIELDS = [
        'Name' => 'Teamname',
        'Nummer' => 'Teamnummer',
        'Institution' => 'Schule oder Institution',
        'Ort' => 'Ort des Teams',
        'Programm' => 'Programm',
    ];

    private const ROOM_FIELDS = [
        'Name' => 'Raumname',
        'Weg' => 'Wegbeschreibung',
        'Barrierefrei' => 'Barrierefrei (ja/nein)',
    ];

    private const TERMIN_FIELDS = [
        'Uhrzeit' => 'Uhrzeit',
        'Bezeichnung' => 'Was passiert',
    ];

    private const HELPER_FIELDS = [
        'Name' => 'Vor- und Nachname',
        'Vorname' => 'Vorname',
        'Nachname' => 'Nachname',
        'Organisation' => 'Organisation',
        'Aufgabe' => 'Aufgaben in diesem Plan',
    ];

    public function __construct(
        private readonly ImportantTimesService $importantTimes,
        private readonly EventTitleService $titles,
    ) {}

    /** Activity code => moment. Joint codes fill the unprefixed keys ({{Zeit.Eröffnung}}, {{Ort.Eröffnung}}). */
    private const JOINT_MOMENTS = [
        'g_opening' => 'Eröffnung',
        'c+f8_opening' => 'Eröffnung',
        'e+c_opening' => 'Eröffnung',
        'g_awards' => 'Preisverleihung',
        'c+f8_awards' => 'Preisverleihung',
        'e+c_awards' => 'Preisverleihung',
    ];

    /**
     * Program id => [activity code => moment]: ceremonies, then the first actions after
     * the opening. A code may name an activity or the group around it (test rounds).
     */
    private const PROGRAM_MOMENTS = [
        2 => [
            'e1_opening' => 'Eröffnung',
            'e1_awards' => 'Preisverleihung',
            'e2_opening' => 'Eröffnung.Nachmittag',
            'e2_awards' => 'Preisverleihung.Nachmittag',
            'e_with_team' => 'Begutachtung',
            'e_with_team@2' => 'Begutachtung.Nachmittag',
        ],
        3 => [
            'c_opening' => 'Eröffnung',
            'c_awards' => 'Preisverleihung',
            'j_with_team' => 'Jury',
            'r_test_round' => 'Testrunde',
        ],
        8 => [
            'f8_opening' => 'Eröffnung',
            'f8_awards' => 'Preisverleihung',
            'f8_j_with_team' => 'Jury',
            'f8_test_round' => 'Testrunde',
        ],
    ];

    private const MOMENT_LABELS = [
        'Eröffnung' => 'Eröffnung',
        'Preisverleihung' => 'Preisverleihung',
        'Eröffnung.Nachmittag' => 'Eröffnung (Nachmittag)',
        'Preisverleihung.Nachmittag' => 'Preisverleihung (Nachmittag)',
        'Jury' => 'Beginn Jury-Runde 1',
        'Testrunde' => 'Beginn Testrunde',
        'Begutachtung' => 'Beginn Begutachtung',
        'Begutachtung.Nachmittag' => 'Beginn Begutachtung (Nachmittag)',
    ];

    /** Program id => [catalog role id => [list name, title]] for the group lists. */
    private const GROUP_ROLES = [
        2 => [9 => ['Gutachter', 'Gutachter:innen']],
        3 => [4 => ['Jury', 'Jury'], 5 => ['Schiedsrichter', 'Schiedsrichter:innen']],
        8 => [22 => ['Jury', 'Jury'], 23 => ['Schiedsrichter', 'Schiedsrichter:innen']],
    ];

    private const GROUP_FIELDS = [
        'Gruppe' => 'Name der Gruppe, z. B. Jury-Gruppe 1 oder Tisch A',
        'Name' => 'Vor- und Nachname, je Person ein Absatz',
    ];

    /**
     * @return list<array{title: string, items: list<array{key: string, label: string, value: string}>}>
     */
    public function groups(Event $event): array
    {
        $event->loadMissing(['regionalPartner', 'seasonRel']);

        $moments = $this->moments((int) $event->id);
        $programs = $this->programs((int) $event->id);
        $teamCounts = DB::table('team')
            ->where('event', $event->id)
            ->groupBy('first_program')
            ->selectRaw('first_program, COUNT(*) as n')
            ->pluck('n', 'first_program');

        $general = [
            $this->item('Veranstaltung', 'Name der Veranstaltung', $this->titles->getEventTitleLong($event)),
            $this->item('Datum', 'Datum, kurz', $this->shortDate($event)),
            $this->item('Datum.lang', 'Datum mit Wochentag', $this->longDate($event)),
            $this->item('Saison', 'Saison', (string) ($event->seasonRel->name ?? '')),
            $this->item('Regionalpartner', 'Regionalpartner', (string) ($event->regionalPartner->name ?? '')),
            $this->item('Region', 'Region', (string) ($event->regionalPartner->region ?? '')),
            $this->item('Link', 'Link zum öffentlichen Plan', (string) ($event->link ?? '')),
            $this->item('WLAN.Name', 'WLAN-Name', (string) ($event->wifi_ssid ?? '')),
            $this->item('WLAN.Passwort', 'WLAN-Passwort', $event->decryptedWifiPassword()),
            $this->item('WLAN.Hinweis', 'Hinweis zum WLAN', trim((string) ($event->wifi_instruction ?? ''))),
            $this->item('Programme', 'Programme der Veranstaltung', implode(', ', array_column($programs, 'official'))),
            $this->item('Teams.Anzahl', 'Teams insgesamt', (string) array_sum($teamCounts->all())),
        ];
        foreach (array_unique(self::JOINT_MOMENTS) as $moment) {
            $found = $this->firstMoment($moments, array_keys(self::JOINT_MOMENTS, $moment, true));
            array_push($general, ...$this->momentItems('', $moment, 'gemeinsam', $found));
        }

        $groups = [['title' => 'Veranstaltung', 'items' => $general]];

        foreach ($programs as $program) {
            $prefix = $program['key'];
            $items = [
                $this->item("{$prefix}.Name", 'Name des Programms', $program['official']),
                $this->item("{$prefix}.Teams.Anzahl", 'Anzahl Teams', (string) ($teamCounts[$program['id']] ?? 0)),
            ];
            foreach (self::PROGRAM_MOMENTS[$program['id']] ?? [] as $code => $moment) {
                array_push($items, ...$this->momentItems("{$prefix}.", $moment, $program['name'], $moments[$code] ?? null));
            }
            $groups[] = ['title' => $program['name'], 'items' => $items];
        }

        return $groups;
    }

    /**
     * Flat key => value map for the filler.
     *
     * @return array<string, string>
     */
    public function values(Event $event): array
    {
        $values = [];
        foreach ($this->groups($event) as $group) {
            foreach ($group['items'] as $item) {
                $values[$item['key']] = $item['value'];
            }
        }

        return $values;
    }

    /**
     * Lists for repeated table rows or paragraphs. Teams and times also per program.
     *
     * @return list<array{title: string, prefix: string, fields: list<array{field: string, label: string}>, items: list<array<string, string>>}>
     */
    public function lists(Event $event): array
    {
        $programs = $this->programs((int) $event->id);
        $programNames = array_column($programs, 'name', 'id');
        $teams = $this->teams((int) $event->id, $programNames);

        $lists = [$this->list('Alle Teams', 'Team', self::TEAM_FIELDS, array_values($teams))];
        foreach ($programs as $program) {
            $own = array_values(array_filter($teams, fn ($team) => $team['Programm'] === $program['name']));
            $lists[] = $this->list("Teams {$program['name']}", "{$program['key']}.Team", self::TEAM_FIELDS, $own);
            // Offered with one group too, then empty, so one template fits both kinds of day.
            if ($program['id'] === FirstProgram::EXPLORE->value) {
                $split = $this->exploreSplit((int) $event->id);
                foreach ([1 => 'Vormittag', 2 => 'Nachmittag'] as $half => $label) {
                    $ids = array_keys(array_filter($split['teams'] ?? [], fn ($group) => $group === $half));
                    $items = array_values(array_filter(array_map(fn ($id) => $teams[$id] ?? null, $ids)));
                    $lists[] = $this->list("Teams {$program['name']} {$label}", "{$program['key']}.{$label}.Team", self::TEAM_FIELDS, $items);
                }
            }
        }

        $lists[] = $this->list('Räume', 'Raum', self::ROOM_FIELDS, $this->rooms((int) $event->id));

        $lanes = $this->importantTimes->forEvent((int) $event->id)['lanes'] ?? [];
        foreach ($programs as $program) {
            $lane = collect($lanes)->firstWhere('program_id', $program['id']);
            $items = array_map(fn ($time) => [
                'Uhrzeit' => Carbon::parse($time['value'])->format('H:i'),
                'Bezeichnung' => (string) $time['label'],
            ], $lane['times'] ?? []);
            $lists[] = $this->list("Wichtige Zeiten {$program['name']}", "{$program['key']}.Termin", self::TERMIN_FIELDS, $items);
        }

        $lists[] = $this->list('Helfer:innen', 'Helfer', self::HELPER_FIELDS, $this->helpers((int) $event->id));

        return $lists;
    }

    /**
     * Prefix => items for the filler.
     *
     * @return array<string, list<array<string, string>>>
     */
    public function listValues(Event $event): array
    {
        $values = [];
        foreach ($this->lists($event) as $list) {
            $values[$list['prefix']] = $list['items'];
        }

        return $values;
    }

    /**
     * Group lists: jury, referees and reviewers per program, one item per group with its
     * members. In a table they repeat a column per group, see PptxTemplateFiller.
     *
     * @return list<array{title: string, prefix: string, fields: list<array{field: string, label: string}>, items: list<array{Gruppe: string, Name: list<string>}>}>
     */
    public function groupLists(Event $event): array
    {
        $eventId = (int) $event->id;
        $maps = StaffingAssignmentLabel::placeMapsForEvent($eventId);
        $lists = [];

        foreach ($this->programs($eventId) as $program) {
            foreach (self::GROUP_ROLES[$program['id']] ?? [] as $roleId => [$name, $title]) {
                $groups = DB::table('event_staffing_group as g')
                    ->join('event_staffing_role as r', 'r.id', '=', 'g.event_staffing_role')
                    ->leftJoin('m_role as mr', 'mr.id', '=', 'r.m_role')
                    ->where('r.event', $eventId)
                    ->where('r.m_role', $roleId)
                    ->where('g.surplus', false)
                    ->orderBy('g.group_index')
                    ->get(['g.id', 'g.group_index', 'r.label', 'r.group_label', 'mr.name as catalog_name']);

                $members = DB::table('event_staffing_assignment as a')
                    ->join('volunteer_person as p', 'p.id', '=', 'a.volunteer_person')
                    ->whereIn('a.event_staffing_group', $groups->pluck('id'))
                    ->get(['a.event_staffing_group', 'p.first_name', 'p.last_name'])
                    ->sortBy(fn ($p) => [mb_strtolower((string) $p->last_name), mb_strtolower((string) $p->first_name)])
                    ->groupBy('event_staffing_group');

                $split = $program['id'] === FirstProgram::EXPLORE->value ? $this->exploreSplit($eventId) : null;
                $items = [];
                foreach ($groups as $group) {
                    $roleLabel = trim((string) ($group->label ?: ($group->catalog_name ?: $title)));
                    $index = (int) $group->group_index;
                    $groupLabel = $group->group_label !== null && $group->group_label !== '' ? (string) $group->group_label : null;
                    $place = StaffingAssignmentLabel::placeLabelForGroup($groupLabel, $roleLabel, $program['id'], $index, $maps);
                    $caption = StaffingAssignmentLabel::containerTitle($groupLabel, $index, $roleLabel, $place);
                    if ($split !== null) {
                        $caption .= $index <= $split['lanes'] ? ' (Vormittag)' : ' (Nachmittag)';
                    }
                    $items[] = [
                        'Gruppe' => $caption,
                        'Name' => ($members[$group->id] ?? collect())
                            ->map(fn ($p) => trim(trim((string) $p->first_name).' '.trim((string) $p->last_name)))
                            ->values()
                            ->all(),
                    ];
                }

                $lists[] = $this->list("{$title} {$program['name']}", "{$program['key']}.{$name}", self::GROUP_FIELDS, $items);
            }
        }

        return $lists;
    }

    /**
     * Prefix => groups for the filler.
     *
     * @return array<string, list<array{Gruppe: string, Name: list<string>}>>
     */
    public function groupListValues(Event $event): array
    {
        return array_column($this->groupLists($event), 'items', 'prefix');
    }

    /**
     * Keys of catalog programs the event lacks ("Explore" when only Challenge runs), so
     * templates for several program mixes fill without warnings.
     *
     * @return list<string>
     */
    public function absentPrograms(Event $event): array
    {
        $attached = array_column($this->programs((int) $event->id), 'id');

        return DB::table('m_first_program')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get(['id', 'name', 'display_name'])
            ->reject(fn ($row) => in_array((int) $row->id, $attached, true))
            ->map(fn ($row) => preg_replace('/[^\p{L}\p{N}]/u', '', (string) ($row->display_name ?: $row->name)) ?: (string) $row->name)
            ->values()
            ->all();
    }

    /**
     * Named conditions for {{?…}} slides. Every value, list and image also works as a
     * condition ("is not empty"), so only what is not already one is listed here.
     *
     * @return list<array{key: string, label: string, holds: bool}>
     */
    public function conditions(Event $event): array
    {
        $attached = array_column($this->programs((int) $event->id), 'id');
        $moments = $this->moments((int) $event->id);

        $conditions = [];
        $catalog = DB::table('m_first_program')->orderBy('sequence')->orderBy('id')->get(['id', 'name', 'display_name']);
        foreach ($catalog as $row) {
            $name = (string) ($row->display_name ?: $row->name);
            $key = preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?: (string) $row->name;
            $conditions[] = [
                'key' => $key,
                'label' => "{$name} ist dabei",
                'holds' => in_array((int) $row->id, $attached, true),
            ];
        }

        $conditions[] = [
            'key' => 'Eröffnung.gemeinsam',
            'label' => 'Gemeinsame Eröffnung aller Programme',
            'holds' => $this->firstMoment($moments, array_keys(self::JOINT_MOMENTS, 'Eröffnung', true)) !== null,
        ];
        $conditions[] = [
            'key' => 'Preisverleihung.gemeinsam',
            'label' => 'Gemeinsame Preisverleihung',
            'holds' => $this->firstMoment($moments, array_keys(self::JOINT_MOMENTS, 'Preisverleihung', true)) !== null,
        ];
        if (in_array(FirstProgram::EXPLORE->value, $attached, true)) {
            $conditions[] = [
                'key' => 'Explore.Nachmittag',
                'label' => 'Explore in zwei Gruppen, am Vormittag und am Nachmittag',
                'holds' => $this->exploreSplit((int) $event->id) !== null,
            ];
        }
        $conditions[] = [
            'key' => 'WLAN',
            'label' => 'WLAN-Name ist eingetragen',
            'holds' => trim((string) ($event->wifi_ssid ?? '')) !== '',
        ];
        $conditions[] = [
            'key' => 'Mehrtägig',
            'label' => 'Veranstaltung über mehrere Tage',
            'holds' => (int) ($event->days ?? 1) > 1,
        ];

        return $conditions;
    }

    /** @return array<string, bool> */
    public function conditionValues(Event $event): array
    {
        return array_column($this->conditions($event), 'holds', 'key');
    }

    /**
     * Pictures for picture placeholders: a picture whose alt text holds the key.
     *
     * @return list<array{key: string, label: string, files: list<array{path?: string, bytes?: string, preview: string}>}>
     */
    public function images(Event $event): array
    {
        $event->loadMissing('seasonRel');
        $programs = $this->programs((int) $event->id);

        $logos = DB::table('logo')
            ->join('event_logo', 'event_logo.logo', '=', 'logo.id')
            ->where('event_logo.event', $event->id)
            ->orderBy('event_logo.sort_order')
            ->orderBy('logo.id')
            ->pluck('logo.path')
            ->map(fn ($path) => $this->file(storage_path('app/public/'.ltrim((string) $path, '/')), '/storage/'.ltrim((string) $path, '/')))
            ->filter()
            ->values()
            ->all();

        $programLogos = [];
        foreach ($programs as $program) {
            $programLogos[$program['key']] = $this->publicFile(ProgramCatalog::logoPath($program['id'], 'hs'));
        }

        $season = strtolower(str_replace(' ', '_', (string) ($event->seasonRel->name ?? '')));
        $images = [
            $this->image('Logos', 'Logos der Veranstaltung, nebeneinander', $logos),
            $this->image('Logo.Saison', 'Saisonlogo', [$this->publicFile(public_path("flow/season_{$season}_v.png"))]),
            $this->image('Logo.FLL', 'FIRST LEGO League', [$this->publicFile(public_path('flow/first+fll_h.png'))]),
            $this->image('Logos.Programme', 'Logos aller Programme, nebeneinander', array_values($programLogos)),
            $this->image('QR.Plan', 'QR-Code zum öffentlichen Plan', [$this->base64File((string) ($event->qrcode ?? ''))]),
            $this->image('QR.WLAN', 'QR-Code fürs WLAN', [$this->base64File((string) ($event->wifi_qrcode ?? ''))]),
        ];
        foreach ($programs as $program) {
            $images[] = $this->image("{$program['key']}.Logo", "Logo {$program['name']}", [$programLogos[$program['key']]]);
        }

        return $images;
    }

    /**
     * Key => image file contents for the filler.
     *
     * @return array<string, list<string>>
     */
    public function imageValues(Event $event): array
    {
        $values = [];
        foreach ($this->images($event) as $image) {
            $values[$image['key']] = array_map(
                fn (array $file) => $file['bytes'] ?? (string) @file_get_contents($file['path']),
                $image['files'],
            );
        }

        return $values;
    }

    /**
     * @param  list<array{path?: string, bytes?: string, preview: string}|null>  $files
     * @return array{key: string, label: string, files: list<array{path?: string, bytes?: string, preview: string}>}
     */
    private function image(string $key, string $label, array $files): array
    {
        return ['key' => $key, 'label' => $label, 'files' => array_values(array_filter($files))];
    }

    /** @return array{path: string, preview: string}|null */
    private function file(string $path, string $preview): ?array
    {
        return is_file($path) ? ['path' => $path, 'preview' => $preview] : null;
    }

    /** A file under public/, previewed by its URL. */
    private function publicFile(string $path): ?array
    {
        $root = rtrim(public_path(), '/').'/';
        if (! str_starts_with($path, $root)) {
            return null;
        }

        return $this->file($path, '/'.implode('/', array_map('rawurlencode', explode('/', substr($path, strlen($root))))));
    }

    /** @return array{bytes: string, preview: string}|null */
    private function base64File(string $base64): ?array
    {
        $bytes = $base64 !== '' ? base64_decode($base64, true) : false;

        return $bytes ? ['bytes' => $bytes, 'preview' => 'data:image/png;base64,'.$base64] : null;
    }

    /**
     * @param  array<string, string>  $fields
     * @param  list<array<string, string>>  $items
     * @return array{title: string, prefix: string, fields: list<array{field: string, label: string}>, items: list<array<string, string>>}
     */
    private function list(string $title, string $prefix, array $fields, array $items): array
    {
        $fieldList = [];
        foreach ($fields as $field => $label) {
            $fieldList[] = ['field' => $field, 'label' => $label];
        }

        return ['title' => $title, 'prefix' => $prefix, 'fields' => $fieldList, 'items' => $items];
    }

    /**
     * @param  array<int, string>  $programNames
     * @return array<int, array<string, string>> team id => fields
     */
    private function teams(int $eventId, array $programNames): array
    {
        $order = array_flip(array_keys($programNames));

        return DB::table('team')
            ->where('event', $eventId)
            ->get(['id', 'name', 'team_number_hot', 'organization', 'location', 'first_program'])
            ->sortBy(fn ($team) => [$order[(int) $team->first_program] ?? 99, (int) $team->team_number_hot, mb_strtolower((string) $team->name)])
            ->keyBy('id')
            ->map(fn ($team) => [
                'Name' => (string) $team->name,
                'Nummer' => (string) ($team->team_number_hot ?? ''),
                'Institution' => (string) ($team->organization ?? ''),
                'Ort' => (string) ($team->location ?? ''),
                'Programm' => (string) ($programNames[(int) $team->first_program] ?? ''),
            ])
            ->all();
    }

    /** @return list<array<string, string>> */
    private function rooms(int $eventId): array
    {
        return DB::table('room')
            ->where('event', $eventId)
            ->orderBy('sequence')
            ->orderBy('name')
            ->get(['name', 'navigation_instruction', 'is_accessible'])
            ->map(fn ($room) => [
                'Name' => (string) $room->name,
                'Weg' => (string) ($room->navigation_instruction ?? ''),
                'Barrierefrei' => $room->is_accessible ? 'ja' : 'nein',
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, string>> */
    private function helpers(int $eventId): array
    {
        $assignments = StaffingAssignmentLabel::assignmentsByPerson($eventId);

        return EventVolunteerRoster::query()
            ->where('event', $eventId)
            ->attending()
            ->with('person')
            ->get()
            ->filter(fn (EventVolunteerRoster $row) => $row->person !== null)
            ->sortBy(fn (EventVolunteerRoster $row) => [
                mb_strtolower((string) $row->person->last_name),
                mb_strtolower((string) $row->person->first_name),
            ])
            ->map(function (EventVolunteerRoster $row) use ($assignments) {
                $person = $row->person;
                $first = trim((string) $person->first_name);
                $last = trim((string) $person->last_name);

                return [
                    'Name' => trim("{$first} {$last}"),
                    'Vorname' => $first,
                    'Nachname' => $last,
                    'Organisation' => (string) ($person->organization ?? ''),
                    'Aufgabe' => implode(', ', array_column($assignments[$person->id] ?? [], 'caption')),
                ];
            })
            ->values()
            ->all();
    }

    /** @return array{key: string, label: string, value: string} */
    private function item(string $key, string $label, string $value): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value];
    }

    /**
     * Programs of the event in catalog order. The key drops spaces and signs: "Future 8+" -> "Future8".
     *
     * @return list<array{id: int, key: string, name: string, official: string}>
     */
    private function programs(int $eventId): array
    {
        return DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $eventId)
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->get(['fp.id', 'fp.name', 'fp.display_name', 'fp.official_name'])
            ->map(function ($row) {
                $name = (string) ($row->display_name ?: $row->name);

                return [
                    'id' => (int) $row->id,
                    'key' => preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?: (string) $row->name,
                    'name' => $name,
                    'official' => trim((string) ($row->official_name ?? '')) ?: $name,
                ];
            })
            ->values()
            ->all();
    }

    /** @var array<int, array{lanes: int, teams: array<int, int>}|null> */
    private array $exploreSplits = [];

    /**
     * Two Explore groups on one day: the judge groups of the morning and team id => 1 (morning)
     * or 2 (afternoon) in plan order, as the slideshows split them. Null unless both groups have teams.
     * Reads the counts itself, because loading PlanParameter tidies up plan data.
     *
     * @return array{lanes: int, teams: array<int, int>}|null
     */
    private function exploreSplit(int $eventId): ?array
    {
        if (array_key_exists($eventId, $this->exploreSplits)) {
            return $this->exploreSplits[$eventId];
        }

        $split = null;
        $planId = DB::table('plan')->where('event', $eventId)->min('id');
        if ($planId !== null) {
            $counts = DB::table('m_parameter')
                ->leftJoin('plan_param_value', function ($join) use ($planId) {
                    $join->on('plan_param_value.parameter', '=', 'm_parameter.id')->where('plan_param_value.plan', $planId);
                })
                ->whereIn('m_parameter.name', ['e1_teams', 'e2_teams', 'e1_lanes'])
                ->get(['m_parameter.name', 'm_parameter.value', 'plan_param_value.set_value'])
                ->mapWithKeys(fn ($row) => [$row->name => (int) ($row->set_value ?? $row->value)]);
            $morning = $counts['e1_teams'] ?? 0;
            $afternoon = $counts['e2_teams'] ?? 0;
            if ($morning > 0 && $afternoon > 0) {
                $split = [
                    'lanes' => $counts['e1_lanes'] ?? 0,
                    'teams' => DB::table('team_plan')
                        ->join('team', 'team.id', '=', 'team_plan.team')
                        ->where('team_plan.plan', $planId)
                        ->where('team.first_program', FirstProgram::EXPLORE->value)
                        ->whereBetween('team_plan.team_number_plan', [1, $morning + $afternoon])
                        ->orderBy('team_plan.team_number_plan')
                        ->pluck('team_plan.team_number_plan', 'team_plan.team')
                        ->map(fn ($number) => (int) $number <= $morning ? 1 : 2)
                        ->all(),
                ];
            }
        }

        return $this->exploreSplits[$eventId] = $split;
    }

    /**
     * Earliest start per moment code (activity or its group) with the rooms used then.
     *
     * @return array<string, array{time: string, rooms: string}>
     */
    private function moments(int $eventId): array
    {
        $planId = (int) (DB::table('plan')->where('event', $eventId)->orderBy('id')->value('id') ?? 0);
        if ($planId === 0) {
            return [];
        }

        // "code@2" is the same code in the afternoon Explore group.
        $keys = array_merge(array_keys(self::JOINT_MOMENTS), ...array_map('array_keys', self::PROGRAM_MOMENTS));
        $codes = array_values(array_filter($keys, fn ($key) => ! str_contains($key, '@')));
        $rows = DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->leftJoin('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
            ->leftJoin('m_activity_type_detail as gtd', 'gtd.id', '=', 'ag.activity_type_detail')
            ->leftJoin('room_type_room as rtr', function ($join) use ($eventId) {
                $join->on('rtr.room_type', '=', 'a.room_type')->where('rtr.event', '=', $eventId);
            })
            ->leftJoin('room as r', 'r.id', '=', 'rtr.room')
            ->where('ag.plan', $planId)
            ->where(fn ($q) => $q->whereIn('atd.code', $codes)->orWhereIn('gtd.code', $codes))
            ->get(['a.start', 'atd.code as code', 'gtd.code as group_code', 'r.name as room', 'ag.explore_group']);

        $found = [];
        foreach ($rows as $row) {
            $code = in_array($row->code, $codes, true) ? $row->code : $row->group_code;
            $targets = [$code];
            if ((int) ($row->explore_group ?? 0) === 2 && in_array("{$code}@2", $keys, true)) {
                $targets[] = "{$code}@2";
            }
            $start = (string) $row->start;
            foreach ($targets as $target) {
                if (! isset($found[$target]) || $start < $found[$target]['start']) {
                    $found[$target] = ['start' => $start, 'rooms' => []];
                }
                if ($start === $found[$target]['start'] && $row->room !== null && $row->room !== '') {
                    $found[$target]['rooms'][(string) $row->room] = true;
                }
            }
        }

        return array_map(function (array $moment) {
            $rooms = array_keys($moment['rooms']);
            natcasesort($rooms);

            return ['time' => Carbon::parse($moment['start'])->format('H:i'), 'rooms' => implode(', ', $rooms)];
        }, $found);
    }

    /**
     * @param  array<string, array{time: string, rooms: string}>  $moments
     * @param  list<string>  $codes
     * @return array{time: string, rooms: string}|null
     */
    private function firstMoment(array $moments, array $codes): ?array
    {
        foreach ($codes as $code) {
            if (isset($moments[$code])) {
                return $moments[$code];
            }
        }

        return null;
    }

    /**
     * {{Zeit.…}} and {{Ort.…}} of one moment.
     *
     * @param  array{time: string, rooms: string}|null  $found
     * @return list<array{key: string, label: string, value: string}>
     */
    private function momentItems(string $prefix, string $moment, string $who, ?array $found): array
    {
        $what = self::MOMENT_LABELS[$moment] ?? $moment;

        return [
            $this->item("{$prefix}Zeit.{$moment}", "Uhrzeit {$what} {$who}", $found['time'] ?? ''),
            $this->item("{$prefix}Ort.{$moment}", "Ort {$what} {$who}", $found['rooms'] ?? ''),
        ];
    }

    private function shortDate(Event $event): string
    {
        if (! $event->date) {
            return '';
        }
        $first = Carbon::parse($event->date);
        $days = max(1, (int) ($event->days ?? 1));
        if ($days === 1) {
            return $first->format('d.m.Y');
        }
        $last = $first->copy()->addDays($days - 1);

        return $first->format('d.').'–'.$last->format('d.m.Y');
    }

    private function longDate(Event $event): string
    {
        if (! $event->date) {
            return '';
        }
        $first = Carbon::parse($event->date)->locale('de');
        $days = max(1, (int) ($event->days ?? 1));
        if ($days === 1) {
            return $first->isoFormat('dddd, D. MMMM YYYY');
        }
        $last = $first->copy()->addDays($days - 1);

        return $first->isoFormat('dddd, D.').' bis '.$last->isoFormat('dddd, D. MMMM YYYY');
    }
}
