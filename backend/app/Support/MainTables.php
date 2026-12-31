<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Dev is the source of the m-tables. A deploy sets Test and Production back to the
 * exported file, so a change made there would be lost.
 */
class MainTables
{
    private const READ_ONLY_HOSTS = [
        'test.flow.hands-on-technology.org',
        'flow.hands-on-technology.org',
    ];

    public static function isReadOnly(Request $request): bool
    {
        if (in_array(strtolower((string) config('app.env')), ['production', 'prod'], true)) {
            return true;
        }

        $hosts = [$request->getHost(), (string) parse_url((string) config('app.url'), PHP_URL_HOST)];

        return array_intersect(array_map('strtolower', $hosts), self::READ_ONLY_HOSTS) !== [];
    }
}
