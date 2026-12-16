<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Payload of a WLAN QR code. The characters \ ; , : " separate or quote fields
 * there, so SSID and password must escape them.
 */
final class WifiQrContent
{
    public static function make(string $ssid, string $password): string
    {
        $ssid = self::escape($ssid);

        return $password === ''
            ? "WIFI:T:nopass;S:{$ssid};;"
            : "WIFI:T:WPA;S:{$ssid};P:".self::escape($password).';;';
    }

    private static function escape(string $value): string
    {
        return addcslashes($value, '\;,:"');
    }
}
