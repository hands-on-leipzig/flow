<?php

namespace App\Export\Admin;

use App\Export\Spreadsheet\SpreadsheetColumn;
use App\Export\Spreadsheet\SpreadsheetColumnType;
use App\Export\Spreadsheet\SpreadsheetDocument;
use App\Export\Spreadsheet\SpreadsheetSheet;
use App\Export\Spreadsheet\SpreadsheetSource;
use DateTimeInterface;

/** Same columns in the same order as the page; where a cell there holds two values, they get a column each. */
final class AdminCockpitSpreadsheetSource implements SpreadsheetSource
{
    /**
     * @param  list<array<string, mixed>>  $events
     * @param  array<int, string>  $programs  id => display name
     */
    public function __construct(
        private readonly array $events,
        private readonly array $programs,
        private readonly DateTimeInterface|string|null $date = null,
    ) {}

    public function document(): SpreadsheetDocument
    {
        $columns = [
            new SpreadsheetColumn('rp', 'RP'),
            new SpreadsheetColumn('date', 'Datum', SpreadsheetColumnType::Day),
            new SpreadsheetColumn('event', 'Event'),
            ...array_map(
                static fn (int $id, string $name) => new SpreadsheetColumn("program_{$id}", $name, SpreadsheetColumnType::Number),
                array_keys($this->programs),
                $this->programs,
            ),
            new SpreadsheetColumn('generator', 'Letzter Generatorlauf', SpreadsheetColumnType::Date),
            new SpreadsheetColumn('generator_count', 'Generatorläufe', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('publish', 'Öffentliche Seite', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('views', 'Zugriffe', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('plan', 'Ablauf'),
            new SpreadsheetColumn('team', 'Teams'),
            new SpreadsheetColumn('rooms', 'Räume'),
            new SpreadsheetColumn('staffing', 'Helfer:innen'),
            new SpreadsheetColumn('params', 'Veränderte Parameter'),
            new SpreadsheetColumn('blocks', 'Extra-Blöcke'),
            new SpreadsheetColumn('helferliste', 'Helfer:innenliste', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('helper_search', 'Suche nach Helfer:innen'),
            new SpreadsheetColumn('prints', 'Drucksachen', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('slideshows', 'Slideshows', SpreadsheetColumnType::Number),
            new SpreadsheetColumn('slideshow_minutes', 'Laufzeit (Min.)', SpreadsheetColumnType::Number),
        ];

        $rows = [];
        foreach ($this->events as $event) {
            $params = $event['param_changes'] ?? null;
            $paramCell = is_array($params)
                ? ((int) ($params['input'] ?? 0)).' + '.((int) ($params['expert'] ?? 0))
                : '';
            $ran = ($event['generator_last_end'] ?? null) !== null && $event['generator_last_end'] !== '';
            $rows[] = [
                $event['regional_partner_name'] ?? '',
                $event['event_date'] ?? '',
                $event['event_name'] ?? '',
                ...array_map(fn (int $id) => $this->teamCell($event, $id), array_keys($this->programs)),
                $event['generator_last_end'] ?? '',
                $ran ? (int) ($event['generator_count'] ?? 0) : null,
                $event['publication_level'] === null ? '' : (int) $event['publication_level'],
                (int) ($event['access_count'] ?? 0),
                $this->liveDot($event['dots']['plan'] ?? null, $ran),
                $ran && ($event['dots']['team'] ?? null) === null ? '?' : $this->liveDot($event['dots']['team'] ?? null, $ran),
                $this->liveDot($event['dots']['rooms'] ?? null, $ran),
                $this->liveDot($event['dots']['staffing'] ?? null, $ran),
                $paramCell,
                $this->extraBlocksCell($event),
                (int) ($event['helferliste_count'] ?? 0),
                ($event['public_helper_search'] ?? false) ? 'ja' : 'nein',
                (int) ($event['print_count'] ?? 0),
                (int) ($event['slideshow_count'] ?? 0),
                (int) ($event['slideshow_minutes'] ?? 0),
            ];
        }

        return new SpreadsheetDocument(
            'Cockpit',
            $this->date,
            [new SpreadsheetSheet('Cockpit', $columns, $rows)],
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function teamCell(array $event, int $programId): ?int
    {
        $teams = $event['teams'] ?? [];
        $value = $teams[(string) $programId] ?? null;

        return $value === null ? null : (int) $value;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function extraBlocksCell(array $event): string
    {
        $blocks = $event['extra_blocks'] ?? null;
        if (! is_array($blocks)) {
            return '';
        }

        return ((int) ($blocks['free'] ?? 0)).' + '.((int) ($blocks['slot'] ?? 0));
    }

    private function liveDot(mixed $value, bool $generatorRan): string
    {
        if (! $generatorRan || $value === null) {
            return '—';
        }

        return $value ? 'rot' : 'ok';
    }
}
