<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Nutzung: how far events are planned, which functions they use and how often their
 * public pages are opened. Every number belongs to an event, never to a person.
 */
class AdminUsageService
{
    /** section, label, unit of the total (null: only the number of events matters), parent for a breakdown */
    private const METRICS = [
        'planned' => ['plan', 'Plan erzeugt', null, null],
        'rooms' => ['plan', 'Räume vollständig', null, null],
        'staffing' => ['plan', 'Helfer:innen zugeordnet', null, null],
        'public_times' => ['plan', 'Mindestens wichtige Zeiten online', null, null],
        'public_full' => ['plan', 'Volle Details online', null, null],

        'roster' => ['features', 'Helfer:innenliste', 'count', null],
        'helper_search' => ['features', 'Suche nach Helfer:innen', null, null],
        'volunteer_data' => ['features', 'Datenabfrage bei Helfer:innen', null, null],
        'team_data' => ['features', 'Datenabfrage bei Teams', null, null],
        'expert_params' => ['features', 'Expertenparameter geändert', 'count', null],
        'wifi' => ['features', 'WLAN', null, null],
        'logos' => ['features', 'Logos', 'count', null],
        'media' => ['features', 'Fotos', 'count', null],
        'prints' => ['features', 'Drucksachen geladen', 'count', null],
        'plan' => ['features', 'Plan', 'count', 'prints'],
        'plan_wifi' => ['features', 'Plan mit WLAN', 'count', 'prints'],
        'overview_sheet' => ['features', 'Übersichtsplan', 'count', 'prints'],
        'gesamtplan' => ['features', 'Gesamtplan', 'count', 'prints'],
        'room_sheets' => ['features', 'Raumpläne', 'count', 'prints'],
        'role_sheets' => ['features', 'Rollenpläne', 'count', 'prints'],
        'teamliste' => ['features', 'Teamliste', 'count', 'prints'],
        'match_plan_score' => ['features', 'Matchplan', 'count', 'prints'],
        'team_signs' => ['features', 'Teamschilder', 'count', 'prints'],
        'name_tags' => ['features', 'Namensschilder', 'count', 'prints'],
        'room_overview' => ['features', 'Raumübersicht', 'count', 'prints'],
        'staffing_list' => ['features', 'Personalliste', 'count', 'prints'],
        'jury_sheets' => ['features', 'Jury-Bögen aus SCORE', 'count', 'prints'],
        'orders-meals' => ['features', 'Bestellliste Essen', 'count', 'prints'],
        'orders-shirts' => ['features', 'Bestellliste T-Shirts', 'count', 'prints'],
        'excel' => ['features', 'Excel geladen', 'count', null],
        'excel_rooms' => ['features', 'Räume', 'count', 'excel'],
        'excel_teams' => ['features', 'Teamdaten', 'count', 'excel'],
        'excel_volunteers' => ['features', 'Helfer:innen', 'count', 'excel'],
        'excel_roster' => ['features', 'Helfer:innenliste', 'count', 'excel'],
        'excel_orders' => ['features', 'Bestellungen', 'count', 'excel'],
        'powerpoint' => ['features', 'PowerPoint erzeugt', 'count', null],
        'stage' => ['features', 'Bühnen-Präsentationen', 'count', null],
        'score_sheets' => ['features', 'SCORE-Bögen', 'count', null],

        'public_page' => ['public', 'Öffentliche Seite', 'count', null],
        'online_schedule' => ['public', 'Online-Zeitplan direkt geöffnet', 'count', null],
        'results' => ['public', 'Ergebnisseite direkt geöffnet', 'count', null],
        'form_team' => ['public', 'Formular für Teams', 'count', null],
        'form_volunteer' => ['public', 'Formular für Helfer:innen', 'count', null],
        'app_check_in' => ['public', 'Check-In App', 'count', null],
        'check_ins' => ['public', 'Check-Ins', 'count', null],
        'app_cockpit' => ['public', 'Cockpit App', 'count', null],
        'displays' => ['public', 'Slideshow auf Bildschirmen', 'minutes', null],
    ];

    private const SECTIONS = [
        'plan' => 'Planungsstand',
        'features' => 'Funktionen',
        'public' => 'Öffentlich und am Tag',
    ];

    public function __construct(private readonly AdminCockpitService $cockpit) {}

    /** @return array<string, string> kinds in s_pdf_download that count as Drucksachen (no Excel, no PowerPoint) => label */
    public static function printLabels(): array
    {
        return array_map(
            static fn (array $metric) => $metric[1],
            array_filter(self::METRICS, static fn (array $metric) => $metric[3] === 'prints'),
        );
    }

    /**
     * @return array{season_id: int, sections: array<string, string>, metrics: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public function payload(int $seasonId): array
    {
        $rows = $this->cockpit->payload($seasonId)['events'];
        $eventIds = array_map(static fn (array $row): int => (int) $row['event_id'], $rows);
        $values = $this->values($eventIds);
        $views = $this->viewsByWeekAndLevel($eventIds);

        $events = [];
        foreach ($rows as $row) {
            $eventId = (int) $row['event_id'];
            $own = $values[$eventId] ?? [];
            $assigned = ($own['assigned'] ?? 0) > 0;
            unset($own['assigned']);

            $ran = ! empty($row['generator_last_end']);
            $level = (int) ($row['publication_level'] ?? 0);
            $own += [
                'planned' => (int) $ran,
                'rooms' => (int) ($ran && ! $row['dots']['rooms']),
                // The dot alone is not enough: it stays off while nobody is assigned at all.
                'staffing' => (int) ($ran && $assigned && ! $row['dots']['staffing']),
                'public_times' => (int) ($level >= 3),
                'public_full' => (int) ($level >= 4),
                'roster' => (int) $row['helferliste_count'],
                'helper_search' => (int) $row['public_helper_search'],
                'expert_params' => (int) ($row['param_changes']['expert'] ?? 0),
                'public_page' => array_sum(array_column($views[$eventId] ?? [], 'count')),
            ];

            $events[] = [
                'event_id' => $eventId,
                'regional_partner_id' => $row['regional_partner_id'],
                'regional_partner_name' => $row['regional_partner_name'],
                'event_name' => $row['event_name'],
                'event_date' => $row['event_date'],
                'event_level' => $row['event_level'],
                'programs' => $row['programs'],
                // For the filters.
                'generator_last_end' => $row['generator_last_end'],
                'publication_level' => $row['publication_level'],
                'helferliste_count' => $row['helferliste_count'],
                // Zero is left out, the payload stays small.
                'values' => (object) array_filter($own),
                'views' => $views[$eventId] ?? [],
            ];
        }

        return [
            'season_id' => $seasonId,
            'sections' => self::SECTIONS,
            'metrics' => $this->metrics(),
            'events' => $events,
        ];
    }

    /** @return list<array{key: string, section: string, label: string, unit: ?string, parent: ?string}> */
    public function metrics(): array
    {
        $out = [];
        foreach (self::METRICS as $key => [$section, $label, $unit, $parent]) {
            $out[] = compact('key', 'section', 'label', 'unit', 'parent');
        }

        return $out;
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, array<string, int>>
     */
    private function values(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $out = [];
        $add = static function (int $event, string $key, int $count) use (&$out): void {
            $out[$event][$key] = ($out[$event][$key] ?? 0) + $count;
        };

        $events = DB::table('event')->whereIn('id', $eventIds)
            ->get(['id', 'wifi_ssid', 'public_team_data_entry', 'public_volunteer_data_entry']);
        foreach ($events as $event) {
            $add((int) $event->id, 'wifi', (int) (trim((string) $event->wifi_ssid) !== ''));
            $add((int) $event->id, 'team_data', (int) (bool) $event->public_team_data_entry);
            $add((int) $event->id, 'volunteer_data', (int) (bool) $event->public_volunteer_data_entry);
        }

        $tables = [
            'logos' => DB::table('event_logo'),
            'media' => DB::table('event_media'),
            // Before the event day SCORE is a playground.
            'score_sheets' => DB::table('scor_sheet')->join('event', 'event.id', '=', 'scor_sheet.event')
                ->whereColumn('scor_sheet.updated_at', '>=', 'event.date'),
            'check_ins' => DB::table('check_in')->where('status', 'checked_in'),
            'assigned' => DB::table('event_staffing_role')
                ->join('event_staffing_assignment', 'event_staffing_assignment.event_staffing_role', '=', 'event_staffing_role.id'),
            // Only presentations somebody chose teams for.
            'stage' => DB::table('stage_presentation')->whereExists(fn ($query) => $query
                ->from('stage_presentation_team')
                ->whereColumn('stage_presentation_team.stage_presentation', 'stage_presentation.id')
                ->whereNotNull('stage_presentation_team.team')),
        ];
        foreach ($tables as $key => $query) {
            foreach ($query->whereIn($query->from.'.event', $eventIds)->selectRaw($query->from.'.event as event, COUNT(*) as n')->groupBy($query->from.'.event')->get() as $row) {
                $add((int) $row->event, $key, (int) $row->n);
            }
        }

        foreach (['s_pdf_download', 's_surface_access'] as $table) {
            $rows = DB::table($table)->whereIn('event', $eventIds)
                ->selectRaw('event, kind, COUNT(*) as n')->groupBy('event', 'kind')->get();
            foreach ($rows as $row) {
                if (! isset(self::METRICS[$row->kind])) {
                    continue;
                }
                $add((int) $row->event, $row->kind, (int) $row->n);
                if ($parent = self::METRICS[$row->kind][3]) {
                    $add((int) $row->event, $parent, (int) $row->n);
                }
            }
        }

        foreach (DB::table('s_display_session')->whereIn('event', $eventIds)->get(['event', 'start', 'last_seen']) as $row) {
            $add((int) $row->event, 'displays', SlideshowUsageService::minutes($row->start, $row->last_seen));
        }

        return $out;
    }

    /**
     * Openings of the public page per week (its Monday) and the level that was published at that moment.
     * The level comes from the history in `publication`. Before the first entry the page shows level 1.
     *
     * @param  list<int>  $eventIds
     * @return array<int, list<array{week: string, level: int, count: int}>>
     */
    private function viewsByWeekAndLevel(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $level = DB::table('publication')
            ->select('level')
            ->whereColumn('publication.event', 'a.event')
            ->whereRaw('publication.last_change <= COALESCE(a.access_time, a.access_date)')
            ->orderByDesc('last_change')
            ->orderByDesc('id')
            ->limit(1);
        $views = DB::table('s_one_link_access as a')
            ->whereIn('a.event', $eventIds)
            ->select('a.event', 'a.access_date')
            ->selectSub($level, 'level');
        $rows = DB::query()->fromSub($views, 'v')
            ->selectRaw('event, access_date, level, COUNT(*) as n')
            ->groupBy('event', 'access_date', 'level')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $week = Carbon::parse($row->access_date)->startOfWeek(Carbon::MONDAY)->toDateString();
            // Level 2 looks like level 1 on the public page.
            $shown = (int) $row->level >= 3 ? (int) $row->level : 1;
            $counts[(int) $row->event][$week][$shown] = ($counts[(int) $row->event][$week][$shown] ?? 0) + (int) $row->n;
        }

        $out = [];
        foreach ($counts as $eventId => $weeks) {
            ksort($weeks);
            foreach ($weeks as $week => $levels) {
                ksort($levels);
                foreach ($levels as $shown => $count) {
                    $out[$eventId][] = ['week' => $week, 'level' => $shown, 'count' => $count];
                }
            }
        }

        return $out;
    }
}
