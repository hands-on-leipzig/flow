<?php

namespace App\Pptx;

use App\Models\Event;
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
