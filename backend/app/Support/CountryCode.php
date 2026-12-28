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
}
