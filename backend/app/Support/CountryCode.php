<?php

namespace App\Support;

final class CountryCode
{
    /** Two-letter code in lower case, or null when the value is empty or unknown. */
    public static function normalize(?string $country): ?string
    {
        $value = mb_strtolower(trim((string) $country));
        if ($value === '') {
            return null;
        }

        return match ($value) {
            'de', 'd', 'deutschland', 'germany' => 'de',
            'at', 'a', 'österreich', 'oesterreich', 'austria' => 'at',
            'ch', 'schweiz', 'switzerland', 'suisse', 'svizzera' => 'ch',
            'fr', 'frankreich', 'france' => 'fr',
            default => preg_match('/^[a-z]{2}$/', $value) === 1 ? $value : null,
        };
    }

    /** Country that an address names itself: "Schweiz", "AT-3100", "CH 7000". */
    public static function markedInAddress(string $address): ?string
    {
        return self::named($address) ?? match (true) {
            preg_match('/\bCH[-\s]\d{4}\b/u', $address) === 1 => 'ch',
            preg_match('/\b(?:AT[-\s]|A-)\d{4}\b/u', $address) === 1 => 'at',
            preg_match('/\b(?:DE[-\s]|D-)\d{5}\b/u', $address) === 1 => 'de',
            default => null,
        };
    }

    /**
     * Country of an event from its venue address, else from its name ("Zu Hause - AT").
     * A line starting with a 5-digit postal code counts as German. A bare 4-digit code
     * stays open: Austria and Switzerland both use them.
     */
    public static function fromVenue(?string $address, ?string $eventName): ?string
    {
        $address = (string) $address;
        $name = (string) $eventName;

        return self::markedInAddress($address)
            ?? (preg_match('/^\s*\d{5}\s+\p{L}/mu', $address) === 1 ? 'de' : null)
            ?? self::named($name)
            ?? (preg_match('/-\s*(AT|CH|DE)\s*$/u', $name, $match) === 1 ? strtolower($match[1]) : null);
    }

    /** Country written out in a text. */
    public static function named(string $text): ?string
    {
        $lower = mb_strtolower($text);

        return match (true) {
            preg_match('/\b(schweiz|switzerland|suisse|svizzera|svizra)\b/u', $lower) === 1 => 'ch',
            preg_match('/\b(österreich|oesterreich|austria)\b/u', $lower) === 1 => 'at',
            preg_match('/\b(deutschland|germany)\b/u', $lower) === 1 => 'de',
            default => null,
        };
    }
}
