<?php

namespace App\Pptx;

use App\Models\Event;
use App\Models\EventVolunteerRoster;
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

    public function __construct(private readonly ImportantTimesService $importantTimes) {}

    /** Ceremony code => key suffix. Joint codes fill the unprefixed key. */
    private const JOINT_TIMES = [
        'g_opening' => 'Zeit.Eröffnung',
        'c+f8_opening' => 'Zeit.Eröffnung',
        'g_awards' => 'Zeit.Preisverleihung',
        'c+f8_awards' => 'Zeit.Preisverleihung',
    ];

    /** Program id => [ceremony code => key suffix]. */
    private const PROGRAM_TIMES = [
        2 => [
            'e1_opening' => 'Zeit.Eröffnung',
            'e1_awards' => 'Zeit.Preisverleihung',
            'e2_opening' => 'Zeit.Eröffnung.Nachmittag',
            'e2_awards' => 'Zeit.Preisverleihung.Nachmittag',
        ],
        3 => ['c_opening' => 'Zeit.Eröffnung', 'c_awards' => 'Zeit.Preisverleihung'],
        8 => ['f8_opening' => 'Zeit.Eröffnung', 'f8_awards' => 'Zeit.Preisverleihung'],
    ];

    /**
     * @return list<array{title: string, items: list<array{key: string, label: string, value: string}>}>
     */
    public function groups(Event $event): array
    {
        $event->loadMissing(['regionalPartner', 'seasonRel']);

        $planId = (int) (DB::table('plan')->where('event', $event->id)->orderBy('id')->value('id') ?? 0);
        $times = $planId > 0 ? $this->ceremonyTimes($planId) : [];
        $programs = $this->programs((int) $event->id);
        $teamCounts = DB::table('team')
            ->where('event', $event->id)
            ->groupBy('first_program')
            ->selectRaw('first_program, COUNT(*) as n')
            ->pluck('n', 'first_program');

        $general = [
            $this->item('Veranstaltung', 'Name der Veranstaltung', (string) $event->name),
            $this->item('Datum', 'Datum, kurz', $this->shortDate($event)),
            $this->item('Datum.lang', 'Datum mit Wochentag', $this->longDate($event)),
            $this->item('Saison', 'Saison', (string) ($event->seasonRel->name ?? '')),
            $this->item('Regionalpartner', 'Regionalpartner', (string) ($event->regionalPartner->name ?? '')),
            $this->item('Region', 'Region', (string) ($event->regionalPartner->region ?? '')),
            $this->item('Link', 'Link zum öffentlichen Plan', (string) ($event->link ?? '')),
            $this->item('WLAN.Name', 'WLAN-Name', (string) ($event->wifi_ssid ?? '')),
            $this->item('WLAN.Passwort', 'WLAN-Passwort', $event->decryptedWifiPassword()),
            $this->item('Programme', 'Programme der Veranstaltung', implode(', ', array_column($programs, 'name'))),
            $this->item('Teams.Anzahl', 'Teams insgesamt', (string) array_sum($teamCounts->all())),
        ];
        foreach (array_unique(self::JOINT_TIMES) as $suffix) {
            $codes = array_keys(self::JOINT_TIMES, $suffix, true);
            $general[] = $this->item($suffix, $this->timeLabel($suffix, 'gemeinsam'), $this->firstTime($times, $codes));
        }

        $groups = [['title' => 'Veranstaltung', 'items' => $general]];

        foreach ($programs as $program) {
            $prefix = $program['key'];
            $items = [
                $this->item("{$prefix}.Name", 'Name des Programms', $program['name']),
                $this->item("{$prefix}.Teams.Anzahl", 'Anzahl Teams', (string) ($teamCounts[$program['id']] ?? 0)),
            ];
            foreach (self::PROGRAM_TIMES[$program['id']] ?? [] as $code => $suffix) {
                $items[] = $this->item("{$prefix}.{$suffix}", $this->timeLabel($suffix, $program['name']), $times[$code] ?? '');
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

        $lists = [$this->list('Alle Teams', 'Team', self::TEAM_FIELDS, $teams)];
        foreach ($programs as $program) {
            $own = array_values(array_filter($teams, fn ($team) => $team['Programm'] === $program['name']));
            $lists[] = $this->list("Teams {$program['name']}", "{$program['key']}.Team", self::TEAM_FIELDS, $own);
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
     * Named conditions for {{?…}} slides. Every value, list and image also works as a
     * condition ("is not empty"), so only what is not already one is listed here.
     *
     * @return list<array{key: string, label: string, holds: bool}>
     */
    public function conditions(Event $event): array
    {
        $attached = array_column($this->programs((int) $event->id), 'id');
        $planId = (int) (DB::table('plan')->where('event', $event->id)->orderBy('id')->value('id') ?? 0);
        $times = $planId > 0 ? $this->ceremonyTimes($planId) : [];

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
            'holds' => $this->firstTime($times, ['g_opening', 'c+f8_opening']) !== '',
        ];
        $conditions[] = [
            'key' => 'Preisverleihung.gemeinsam',
            'label' => 'Gemeinsame Preisverleihung',
            'holds' => $this->firstTime($times, ['g_awards', 'c+f8_awards']) !== '',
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
            $programLogos[$program['key']] = $this->publicFile(ProgramCatalog::logoPath($program['id'], 'h'));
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
     * @return list<array<string, string>>
     */
    private function teams(int $eventId, array $programNames): array
    {
        $order = array_flip(array_keys($programNames));

        return DB::table('team')
            ->where('event', $eventId)
            ->get(['name', 'team_number_hot', 'organization', 'location', 'first_program'])
            ->sortBy(fn ($team) => [$order[(int) $team->first_program] ?? 99, (int) $team->team_number_hot, mb_strtolower((string) $team->name)])
            ->map(fn ($team) => [
                'Name' => (string) $team->name,
                'Nummer' => (string) ($team->team_number_hot ?? ''),
                'Institution' => (string) ($team->organization ?? ''),
                'Ort' => (string) ($team->location ?? ''),
                'Programm' => (string) ($programNames[(int) $team->first_program] ?? ''),
            ])
            ->values()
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
     * @return list<array{id: int, key: string, name: string}>
     */
    private function programs(int $eventId): array
    {
        return DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $eventId)
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->get(['fp.id', 'fp.name', 'fp.display_name'])
            ->map(function ($row) {
                $name = (string) ($row->display_name ?: $row->name);

                return [
                    'id' => (int) $row->id,
                    'key' => preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?: (string) $row->name,
                    'name' => $name,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Earliest start per ceremony code, as HH:MM.
     *
     * @return array<string, string>
     */
    private function ceremonyTimes(int $planId): array
    {
        $codes = array_merge(array_keys(self::JOINT_TIMES), ...array_map('array_keys', self::PROGRAM_TIMES));

        return DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
            ->where('ag.plan', $planId)
            ->whereIn('atd.code', $codes)
            ->groupBy('atd.code')
            ->selectRaw('atd.code as code, MIN(a.start) as start')
            ->pluck('start', 'code')
            ->map(fn ($start) => Carbon::parse($start)->format('H:i'))
            ->all();
    }

    /**
     * @param  array<string, string>  $times
     * @param  list<string>  $codes
     */
    private function firstTime(array $times, array $codes): string
    {
        foreach ($codes as $code) {
            if (isset($times[$code])) {
                return $times[$code];
            }
        }

        return '';
    }

    private function timeLabel(string $suffix, string $who): string
    {
        $what = str_contains($suffix, 'Eröffnung') ? 'Eröffnung' : 'Preisverleihung';
        $afternoon = str_ends_with($suffix, 'Nachmittag') ? ' (Nachmittag)' : '';

        return "Uhrzeit {$what} {$who}{$afternoon}";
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
