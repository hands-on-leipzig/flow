<?php

namespace App\Support;

use App\Services\EventPublicInfoService;
use Carbon\Carbon;

/**
 * Plain-text ICS DESCRIPTION with the content of the public page at the published level
 * (PublicSchedulePayload), but without e-mail addresses.
 */
final class IcsDescription
{
    /**
     * @param  array<string, mixed>  $payload  PublicSchedulePayload::from
     * @param  list<string>  $programNames  program labels at the event, catalog order
     */
    public static function fromPublicPayload(array $payload, ?string $pageUrl = null, array $programNames = []): string
    {
        $level = (int) ($payload['level'] ?? 1);
        $blocks = [
            self::header($programNames, $payload['contact'] ?? []),
            $level >= 3 ? self::times($payload['plan']['lanes'] ?? [], (int) ($payload['days'] ?? 1) > 1) : '',
            self::qualification($payload['qualification'] ?? []),
            self::teams($payload['teams']['lanes'] ?? []),
        ];
        $text = implode("\n\n", array_filter($blocks));

        if ($pageUrl !== null && $pageUrl !== '') {
            $text .= ($text === '' ? '' : "\n\n").($level >= 4 ? 'Online-Zeitplan: ' : 'Weitere Informationen: ').$pageUrl;
        }

        return $text;
    }

    /**
     * @param  list<mixed>  $programNames
     */
    private static function header(array $programNames, mixed $contacts): string
    {
        $lines = [];
        $names = array_filter(array_map(self::programName(...), $programNames));
        if ($names !== []) {
            $lines[] = 'Programme: '.implode(', ', $names);
        }
        foreach (is_array($contacts) ? $contacts : [] as $contact) {
            if (! is_array($contact)) {
                continue;
            }
            $parts = array_filter([self::oneLine($contact['contact'] ?? null), self::oneLine($contact['contact_infos'] ?? null)]);
            if ($parts !== []) {
                $lines[] = 'Kontakt: '.implode(', ', $parts);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $lanes  ImportantTimesService lanes
     */
    private static function times(array $lanes, bool $multiDay): string
    {
        $blocks = [];
        foreach ($lanes as $lane) {
            $lines = [];
            foreach ($lane['times'] ?? [] as $time) {
                // Plan times are stored as local wall-clock time.
                $at = Carbon::parse((string) $time['value'])->locale('de');
                $lines[] = ($multiDay ? $at->isoFormat('dd DD.MM.').' ' : '')
                    .$at->format('H:i').' · '.self::oneLine($time['label'] ?? null);
            }
            if ($lines !== []) {
                $blocks[] = self::laneName($lane)."\n".implode("\n", $lines);
            }
        }

        return $blocks === [] ? '' : "Wichtige Zeiten\n".implode("\n\n", $blocks);
    }

    /**
     * Same wording as qualificationText() in the frontend.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function qualification(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $spots = (int) ($row['spots'] ?? 0);
            $target = self::oneLine($row['qualifies_to']['name'] ?? null);
            $text = match (true) {
                $spots > 0 && $target !== '' => ($spots === 1 ? '1 Platz' : $spots.' Plätze').' für '.$target,
                $spots > 0 => $spots === 1 ? '1 Quali-Platz' : $spots.' Quali-Plätze',
                $target !== '' => 'Qualifikation für '.$target,
                default => '',
            };
            if ($text !== '') {
                $lines[] = self::oneLine($row['name'] ?? null).': '.$text;
            }
        }

        return $lines === [] ? '' : "Qualifikation\n".implode("\n", $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $lanes
     */
    private static function teams(array $lanes): string
    {
        $blocks = [];
        foreach ($lanes as $lane) {
            $lines = [];
            foreach ($lane['teams'] ?? [] as $team) {
                $lines[] = implode(' · ', array_filter(
                    array_map(self::oneLine(...), [$team['ref'] ?? null, $team['name'] ?? null, $team['organization'] ?? null, $team['location'] ?? null]),
                    fn (string $part) => $part !== ''
                ));
            }
            $lines = array_filter($lines);
            if ($lines !== []) {
                $capacity = (int) ($lane['capacity'] ?? 0);
                $blocks[] = self::laneName($lane).($capacity > 0 ? ' ('.count($lines).' von '.$capacity.')' : '')
                    ."\n".implode("\n", $lines);
            }
        }

        return $blocks === [] ? '' : "Angemeldete Teams\n".implode("\n\n", $blocks);
    }

    /** @param array<string, mixed> $lane */
    private static function laneName(array $lane): string
    {
        return self::programName($lane['official_name'] ?? $lane['name'] ?? null) ?: 'Programm';
    }

    private static function programName(mixed $value): string
    {
        $label = self::oneLine($value);
        if ($label === '') {
            return '';
        }
        $plain = ProgramCatalog::plainFromOfficialHtml($label);

        return ProgramCatalog::officialNamePlain($plain, $plain);
    }

    /** Every text of an entry passes here, so no e-mail address gets through. */
    private static function oneLine(mixed $value): string
    {
        return is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', EventPublicInfoService::withoutEmails((string) $value)) ?? '') : '';
    }
}
