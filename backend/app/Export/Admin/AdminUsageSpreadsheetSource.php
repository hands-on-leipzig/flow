<?php

namespace App\Export\Admin;

use App\Export\Spreadsheet\SpreadsheetColumn;
use App\Export\Spreadsheet\SpreadsheetColumnType;
use App\Export\Spreadsheet\SpreadsheetDocument;
use App\Export\Spreadsheet\SpreadsheetSheet;
use App\Export\Spreadsheet\SpreadsheetSource;

final class AdminUsageSpreadsheetSource implements SpreadsheetSource
{
    /**
     * @param  array<string, string>  $sections
     * @param  list<array<string, mixed>>  $metrics
     * @param  list<array<string, mixed>>  $events
     */
    public function __construct(
        private readonly array $sections,
        private readonly array $metrics,
        private readonly array $events,
    ) {}

    public function document(): SpreadsheetDocument
    {
        return new SpreadsheetDocument('Nutzung', null, [
            $this->overview(),
            $this->perEvent(),
            $this->publicPage(),
        ]);
    }

    private function overview(): SpreadsheetSheet
    {
        $total = count($this->events);
        $rows = [];
        foreach ($this->metrics as $metric) {
            $values = array_filter(array_map(fn (array $event) => $this->value($event, $metric['key']), $this->events));
            $rows[] = [
                $this->sections[$metric['section']],
                $this->label($metric),
                count($values),
                $total > 0 ? (int) round(count($values) / $total * 100) : 0,
                $metric['unit'] === null ? null : array_sum($values),
            ];
        }

        return new SpreadsheetSheet('Übersicht', [
            new SpreadsheetColumn('section', 'Bereich'),
            new SpreadsheetColumn('label', 'Was'),
            new SpreadsheetColumn('events', "Veranstaltungen (von {$total})", SpreadsheetColumnType::Number),
            new SpreadsheetColumn('share', 'Anteil in %', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('sum', 'Summe', SpreadsheetColumnType::Number),
        ], $rows);
    }

    private function perEvent(): SpreadsheetSheet
    {
        $columns = [
            new SpreadsheetColumn('rp', 'RP'),
            new SpreadsheetColumn('date', 'Datum', SpreadsheetColumnType::Day),
            new SpreadsheetColumn('event', 'Event'),
        ];
        foreach ($this->metrics as $metric) {
            $columns[] = new SpreadsheetColumn($metric['key'], $this->label($metric), SpreadsheetColumnType::Number);
        }
        $rows = array_map(fn (array $event) => [
            $event['regional_partner_name'] ?? '',
            $event['event_date'] ?? '',
            $event['event_name'],
            ...array_map(fn (array $metric) => $this->value($event, $metric['key']), $this->metrics),
        ], $this->events);

        return new SpreadsheetSheet('Veranstaltungen', $columns, $rows);
    }

    private function publicPage(): SpreadsheetSheet
    {
        $rows = [];
        foreach ($this->events as $event) {
            foreach ($event['views'] as $view) {
                $rows[] = [
                    $event['regional_partner_name'] ?? '',
                    $event['event_name'],
                    $view['week'],
                    match ($view['level']) {
                        3 => 'Nur wichtige Zeiten',
                        4 => 'Volle Details',
                        default => 'Nur das Datum',
                    },
                    $view['count'],
                ];
            }
        }

        return new SpreadsheetSheet('Öffentliche Seite', [
            new SpreadsheetColumn('rp', 'RP'),
            new SpreadsheetColumn('event', 'Event'),
            new SpreadsheetColumn('week', 'Woche ab', SpreadsheetColumnType::Day),
            new SpreadsheetColumn('level', 'Stufe beim Aufruf'),
            new SpreadsheetColumn('count', 'Aufrufe', SpreadsheetColumnType::Number),
        ], $rows);
    }

    /** @param  array<string, mixed>  $metric */
    private function label(array $metric): string
    {
        $label = $metric['label'].($metric['unit'] === 'minutes' ? ' (Minuten)' : '');
        if ($metric['parent'] === null) {
            return $label;
        }
        $parents = array_column($this->metrics, 'label', 'key');

        return $parents[$metric['parent']].': '.$label;
    }

    /** @param  array<string, mixed>  $event */
    private function value(array $event, string $key): int
    {
        return (int) (((array) $event['values'])[$key] ?? 0);
    }
}
