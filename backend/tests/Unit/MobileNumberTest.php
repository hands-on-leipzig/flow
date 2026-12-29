<?php

namespace Tests\Unit;

use App\Support\GermanMobileNumber;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MobileNumberTest extends TestCase
{
    #[Test]
    public function it_keeps_german_numbers_on_the_existing_format(): void
    {
        $expected = ['ok' => true, 'normalized' => '+49 170 1234567'];

        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('0170 1234567'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('+49 170 1234567'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('0049 170 1234567'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('491701234567'));
    }

    #[Test]
    public function it_drops_a_german_trunk_zero_after_the_calling_code(): void
    {
        $expected = ['ok' => true, 'normalized' => '+49 151 44157070'];

        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('+49 0151 44157070'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('+49 (0)151 44157070'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('0049 0151 44157070'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('49015144157070'));
    }

    #[Test]
    public function it_accepts_dashes_and_non_breaking_spaces_as_separators(): void
    {
        $expected = ['ok' => true, 'normalized' => '+49 151 44157070'];

        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('0151 – 44157070'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize('0151 — 44157070'));
        $this->assertSame($expected, GermanMobileNumber::validateAndNormalize("0151\u{00A0}44157070"));
        $this->assertSame(
            ['ok' => false, 'error' => 'Ungültige Mobilnummer'],
            GermanMobileNumber::validateAndNormalize('0151 ~ 44157070'),
        );
    }

    #[Test]
    public function it_does_not_relax_german_length_rules(): void
    {
        $this->assertSame(
            ['ok' => false, 'error' => 'Ungültige Mobilnummer'],
            GermanMobileNumber::validateAndNormalize('+49 1701234567890'),
        );
    }

    #[Test]
    public function it_treats_placeholders_as_empty(): void
    {
        $this->assertSame(['ok' => true, 'normalized' => null], GermanMobileNumber::validateAndNormalize(null));
        $this->assertSame(['ok' => true, 'normalized' => null], GermanMobileNumber::validateAndNormalize(''));
        $this->assertSame(['ok' => true, 'normalized' => null], GermanMobileNumber::validateAndNormalize('n/a'));
        $this->assertSame(['ok' => true, 'normalized' => null], GermanMobileNumber::validateAndNormalize('-'));
    }

    #[Test]
    public function it_accepts_other_countries_when_a_calling_code_is_present(): void
    {
        $swiss = ['ok' => true, 'normalized' => '+41 791234567'];

        $this->assertSame($swiss, GermanMobileNumber::validateAndNormalize('+41 79 123 45 67'));
        $this->assertSame($swiss, GermanMobileNumber::validateAndNormalize('0041 79 123 45 67'));
        $this->assertSame($swiss, GermanMobileNumber::validateAndNormalize('+41 (0)79 123 45 67'));
        $this->assertSame(
            ['ok' => true, 'normalized' => '+1 4155552671'],
            GermanMobileNumber::validateAndNormalize('+1 (415) 555-2671'),
        );
    }

    #[Test]
    public function it_rejects_unknown_short_and_national_foreign_numbers(): void
    {
        $invalid = ['ok' => false, 'error' => 'Ungültige Mobilnummer'];

        $this->assertSame($invalid, GermanMobileNumber::validateAndNormalize('+999 123456789'));
        $this->assertSame($invalid, GermanMobileNumber::validateAndNormalize('+41 79'));
        $this->assertSame($invalid, GermanMobileNumber::validateAndNormalize('079 123 45 67'));
    }

    #[Test]
    public function it_reads_a_leading_zero_as_a_number_of_the_event_country(): void
    {
        $normalize = fn (string $raw, ?string $country) => GermanMobileNumber::validateAndNormalize($raw, $country)['normalized'] ?? null;

        $this->assertSame('+43 6641234567', $normalize('0664 1234567', 'at'));
        $this->assertSame('+41 791234567', $normalize('079 123 45 67', 'ch'));
        $this->assertSame('+49 170 1234567', $normalize('0170 1234567', 'de'));
        $this->assertSame('+49 170 1234567', $normalize('0170 1234567', null));
        // A calling code always wins over the event country.
        $this->assertSame('+49 170 1234567', $normalize('+49 170 1234567', 'at'));
        $this->assertSame('+41 791234567', $normalize('0041 79 123 45 67', 'at'));
        $this->assertNull($normalize('079 123 45 67', 'de'));
    }
}
