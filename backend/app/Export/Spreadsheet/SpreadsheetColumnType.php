<?php

namespace App\Export\Spreadsheet;

enum SpreadsheetColumnType: string
{
    case String = 'string';
    case Number = 'number';
    case Bool = 'bool';
    /** Point in time, shown with the time in Europe/Berlin */
    case Date = 'date';
    /** Calendar day without a time */
    case Day = 'day';

    public static function fromDefinition(mixed $type): self
    {
        if ($type instanceof self) {
            return $type;
        }

        return match ((string) ($type ?? 'string')) {
            'number' => self::Number,
            'bool', 'boolean' => self::Bool,
            'date', 'datetime' => self::Date,
            'day' => self::Day,
            default => self::String,
        };
    }
}
