<?php

namespace App\Export\Orders;

use App\Export\Spreadsheet\SpreadsheetColumn;
use App\Export\Spreadsheet\SpreadsheetColumnType;
use App\Export\Spreadsheet\SpreadsheetDocument;
use App\Export\Spreadsheet\SpreadsheetSheet;
use App\Export\Spreadsheet\SpreadsheetSource;
use App\Models\Event;
use App\Services\EventTitleService;
use App\Support\EventOrderSummary;

/** The numbers of the page „Bestellungen“. Goes to suppliers, so it never contains names. */
final class OrderSummarySpreadsheetSource implements SpreadsheetSource
{
    public function __construct(private readonly Event $event) {}

    public function document(): SpreadsheetDocument
    {
        $summary = EventOrderSummary::forEvent($this->event);
        $people = $summary['people'];

        $sheets = [$this->sheet('Personen', 'Personen', [
            ['label' => 'Erwachsene', ...$people['adults']],
            ['label' => 'Kinder', ...$people['children']],
            ['label' => 'Gesamt', ...$people['total']],
        ])];
        if ($summary['meals']['enabled']) {
            $sheets[] = $this->sheet('Essen', 'Essen', $this->withTotals($summary['meals']));
        }
        if ($summary['shirts']['enabled']) {
            $sheets[] = $this->shirtSheet($summary['shirts']);
        }

        return new SpreadsheetDocument(
            'Bestellungen',
            $this->event->date,
            $sheets,
            app(EventTitleService::class)->getEventTitleLong($this->event),
            'Bestellungen',
        );
    }

    /**
     * @param  array<string, mixed>  $block
     * @return list<array<string, mixed>>
     */
    private function withTotals(array $block): array
    {
        return [
            ...$block['rows'],
            ['label' => 'Rückmeldung fehlt', ...$block['missing']],
            ['label' => 'Gesamt', ...$block['total']],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function sheet(string $title, string $heading, array $rows): SpreadsheetSheet
    {
        return new SpreadsheetSheet($title, $this->columns($heading, ['Teams', 'Helfer:innen', 'Gesamt']), array_map(
            fn (array $row) => [$row['label'], $row['teams'], $row['helpers'], $row['teams'] + (int) $row['helpers']],
            $rows,
        ));
    }

    /**
     * Sizes in the rows, cuts in the columns.
     *
     * @param  array<string, mixed>  $shirts
     */
    private function shirtSheet(array $shirts): SpreadsheetSheet
    {
        $rows = [];
        foreach ($this->withTotals($shirts) as $row) {
            $cells = [$row['label']];
            foreach ($shirts['cuts'] as $cut) {
                $cells[] = $row['cuts'][$cut['key']] ?? null;
            }
            $cells[] = $row['helpers'];
            $rows[] = $cells;
        }

        return new SpreadsheetSheet(
            'T-Shirts',
            $this->columns('Größe', [...array_column($shirts['cuts'], 'label'), 'Gesamt']),
            $rows,
        );
    }

    /**
     * @param  list<string>  $numberLabels
     * @return list<SpreadsheetColumn>
     */
    private function columns(string $heading, array $numberLabels): array
    {
        return [
            new SpreadsheetColumn('label', $heading),
            ...array_map(
                fn (string $label) => new SpreadsheetColumn($label, $label, SpreadsheetColumnType::Number),
                $numberLabels,
            ),
        ];
    }
}
