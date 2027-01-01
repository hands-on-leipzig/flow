<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the last answer of DRAHT per event for outputs that must not wait for DRAHT (calendar feed).
 * Only what the public page shows, and no e-mail addresses.
 */
class EventPublicInfoService
{
    /** An unchanged answer refreshes the time stamp at most this often. */
    private const TOUCH_MINUTES = 60;

    /**
     * Never throws: the callers are the DRAHT sync and the public page.
     *
     * @param  array<string, mixed>  $data  merged data of DrahtController::fetchScheduleData
     * @param  list<int>  $failedPrograms  programs DRAHT did not answer for; their last state stays
     */
    public function remember(int $eventId, array $data, array $failedPrograms = []): void
    {
        try {
            $row = DB::table('event_public_info')->where('event', $eventId)->first(['data', 'fetched_at']);
            $old = $this->decode($row->data ?? null);
            $json = json_encode(
                $this->merge($this->slim($data), $old, $failedPrograms),
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
            $now = Carbon::now();

            if ($row === null) {
                DB::table('event_public_info')->insertOrIgnore(['event' => $eventId, 'data' => $json, 'fetched_at' => $now]);
            } elseif ($row->data !== $json || $row->fetched_at === null
                || Carbon::parse($row->fetched_at)->lt($now->copy()->subMinutes(self::TOUCH_MINUTES))) {
                DB::table('event_public_info')->where('event', $eventId)->update(['data' => $json, 'fetched_at' => $now]);
            }
        } catch (\Throwable $e) {
            Log::warning('Public info of event not stored', ['event_id' => $eventId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed> shaped like the DRAHT data PublicSchedulePayload expects
     */
    public function decode(?string $json): array
    {
        $data = $json !== null ? json_decode($json, true) : null;

        return (is_array($data) ? $data : []) + ['address' => null, 'contact' => [], 'programs' => []];
    }

    public static function withoutEmails(string $text): string
    {
        return preg_replace('/(?:mailto:)?[^\s<>,;:()"\']+@[^\s<>,;:()"\']+/u', '', $text) ?? '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{address: ?string, contact: list<array<string, string>>, programs: list<array<string, mixed>>}
     */
    private function slim(array $data): array
    {
        $contacts = [];
        foreach (is_array($data['contact'] ?? null) ? $data['contact'] : [] as $contact) {
            if (! is_array($contact)) {
                continue;
            }
            $kept = array_filter([
                'contact' => $this->text($contact['contact'] ?? null),
                'contact_infos' => $this->text($contact['contact_infos'] ?? null),
            ]);
            if ($kept !== []) {
                $contacts[] = $kept;
            }
        }

        $programs = [];
        foreach ($data['programs'] ?? [] as $program) {
            if (! is_array($program['scheduledata'] ?? null)) {
                continue;
            }
            $teams = [];
            foreach (is_array($program['teams'] ?? null) ? $program['teams'] : [] as $team) {
                if (is_array($team)) {
                    $teams[] = [
                        'ref' => $team['ref'] ?? $team['number'] ?? $team['team_number_hot'] ?? null,
                        'name' => $team['name'] ?? null,
                        'organization' => $team['organization'] ?? null,
                        'location' => $team['location'] ?? null,
                    ];
                }
            }
            $target = $program['scheduledata']['qualifies_to'] ?? null;
            $programs[] = [
                'first_program' => (int) $program['first_program'],
                'capacity' => (int) ($program['capacity'] ?? 0),
                'teams' => $teams,
                'scheduledata' => [
                    'quali_spots' => (int) ($program['scheduledata']['quali_spots'] ?? 0),
                    'qualifies_to' => is_array($target) ? ['name' => $target['name'] ?? null] : null,
                ],
            ];
        }

        return ['address' => $this->address($data['address'] ?? null), 'contact' => $contacts, 'programs' => $programs];
    }

    /**
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     * @param  list<int>  $failedPrograms
     * @return array<string, mixed>
     */
    private function merge(array $new, array $old, array $failedPrograms): array
    {
        // Without any usable answer, or with a part missing, an empty value means "not known".
        if ($failedPrograms !== [] || $new['programs'] === []) {
            $new['address'] ??= $old['address'];
            $new['contact'] = $new['contact'] ?: $old['contact'];
        }
        foreach ($old['programs'] as $program) {
            if (in_array((int) $program['first_program'], $failedPrograms, true)) {
                $new['programs'][] = $program;
            }
        }
        usort($new['programs'], fn (array $a, array $b) => $a['first_program'] <=> $b['first_program']);

        return $new;
    }

    private function address(mixed $address): ?string
    {
        if (is_array($address)) {
            $named = array_intersect_key($address, array_flip(['name', 'street', 'line1', 'zip', 'city']));
            $address = implode("\n", array_filter($named ?: $address, fn ($part) => is_scalar($part) && trim((string) $part) !== ''));
        }
        $lines = preg_split('/\R/u', is_scalar($address) ? (string) $address : '') ?: [];

        return implode(', ', array_filter(array_map(trim(...), $lines), fn ($line) => $line !== '')) ?: null;
    }

    private function text(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $text = self::withoutEmails((string) $value);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '', " ,;:-()<>");
    }
}
