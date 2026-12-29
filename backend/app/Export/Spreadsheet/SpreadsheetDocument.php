<?php

namespace App\Export\Spreadsheet;

use DateTimeInterface;

final class SpreadsheetDocument
{
    /**
     * @param  list<SpreadsheetSheet>  $sheets
     * @param  string|null  $title  Title in the file properties; null uses the name of the first sheet
     */
    public function __construct(
        public readonly string $filenameStem,
        public readonly DateTimeInterface|string|null $date,
        public readonly array $sheets,
        public readonly string $subject = '',
        public readonly ?string $title = null,
    ) {}
}
