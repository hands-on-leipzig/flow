<?php

namespace App\Scor;

/**
 * Coach result mail stays inside FLOW on dev and test.
 * Production sends it to the team's coaches.
 */
final class ScorMailRoute
{
    public const SINK = 'flow@hands-on-technology.org';

    private const PRODUCTION_HOSTS = [
        'flow.hands-on-technology.org',
        'score.hands-on-technology.org',
    ];

    /**
     * @param  list<string>  $coachEmails
     * @return list<string>
     */
    public static function recipients(array $coachEmails): array
    {
        if (!self::production()) {
            return [self::SINK];
        }

        return array_values(array_unique($coachEmails));
    }

    public static function production(): bool
    {
        $host = strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?? ''));
        if (str_contains($host, 'dev.') || str_contains($host, 'test.')) {
            return false;
        }

        return in_array($host, self::PRODUCTION_HOSTS, true);
    }
}
