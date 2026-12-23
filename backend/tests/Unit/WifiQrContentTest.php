<?php

namespace Tests\Unit;

use App\Support\WifiQrContent;
use PHPUnit\Framework\TestCase;

/**
 * FLOW-1322: SSID and password with separator characters must stay one field.
 */
class WifiQrContentTest extends TestCase
{
    public function test_plain_values_are_unchanged(): void
    {
        $this->assertSame('WIFI:T:WPA;S:Gast;P:geheim$#)~];;', WifiQrContent::make('Gast', 'geheim$#)~]'));
        $this->assertSame('WIFI:T:nopass;S:Gast;;', WifiQrContent::make('Gast', ''));
    }

    public function test_separator_characters_are_escaped(): void
    {
        $this->assertSame(
            'WIFI:T:WPA;S:A\;B\:C;P:p\,q\\\\r\"s;;',
            WifiQrContent::make('A;B:C', 'p,q\\r"s'),
        );
    }
}
