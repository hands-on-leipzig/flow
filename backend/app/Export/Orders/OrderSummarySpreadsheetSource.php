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
            $sheets[] = $this->sheet('T-Shirts', 'T-Shirt', $this->withTotals($summary['shirts']), false);
        }

        return new SpreadsheetDocument(
            'Bestellungen',
            $this->event->date,
            $sheets,
            app(EventTitleService::class)->getEventTitleLong($this->event),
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
    private function sheet(string $title, string $heading, array $rows, bool $withTeams = true): SpreadsheetSheet
    {
        $number = SpreadsheetColumnType::Number;
        $columns = [new SpreadsheetColumn('label', $heading)];
        if ($withTeams) {
            $columns[] = new SpreadsheetColumn('teams', 'Teams', $number);
        }
        $columns[] = new SpreadsheetColumn('helpers', 'Helfer:innen', $number);
        if ($withTeams) {
            $columns[] = new SpreadsheetColumn('total', 'Gesamt', $number);
        }

        return new SpreadsheetSheet($title, $columns, array_map(
            fn (array $row) => $withTeams
                ? [$row['label'], $row['teams'], $row['helpers'], $row['teams'] + (int) $row['helpers']]
                : [$row['label'], $row['helpers']],
            $rows,
        ));
    }
}
