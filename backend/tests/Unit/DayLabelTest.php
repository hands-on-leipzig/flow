<?php

namespace Tests\Unit;

use App\Print\DayLabel;
use PHPUnit\Framework\TestCase;

/**
 * Day headings on the print sheets of multi-day events (finale).
 */
class DayLabelTest extends TestCase
{
    public function test_label_has_weekday_and_day_without_leading_zero(): void
    {
        $this->assertSame('Freitag, 9. April', DayLabel::label('2027-04-09'));
        $this->assertSame('Samstag, 10. April', DayLabel::label('2027-04-10'));
        $this->assertSame('Montag, 1. März', DayLabel::label('2027-03-01'));
    }

    public function test_label_is_empty_for_an_invalid_day(): void
    {
        $this->assertSame('', DayLabel::label(''));
        $this->assertSame('', DayLabel::label('2027-02-30'));
        $this->assertSame('', DayLabel::label('morgen'));
    }

    public function test_day_of_takes_the_date_part(): void
    {
        $this->assertSame('2027-04-09', DayLabel::dayOf('2027-04-09 08:15:00'));
        $this->assertSame('2027-04-09', DayLabel::dayOf('2027-04-09'));
        $this->assertSame('', DayLabel::dayOf('08:15'));
        $this->assertSame('', DayLabel::dayOf(null));
    }

    public function test_only_several_days_span_days(): void
    {
        $this->assertTrue(DayLabel::spansDays(['2027-04-09', '', '2027-04-10']));
        $this->assertFalse(DayLabel::spansDays(['2027-04-09', '2027-04-09']));
        $this->assertFalse(DayLabel::spansDays(['', '']));
        $this->assertFalse(DayLabel::spansDays([]));
    }
}
