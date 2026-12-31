<?php

namespace App\Services;

use App\Models\DisplaySession;
use App\Models\Event;
use App\Models\OneLinkAccess;
use App\Models\SurfaceAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PublicAccessRecorder
{
    public const SURFACE_KINDS = [
        'form_volunteer',
        'form_team',
        'app_check_in',
        'app_cockpit',
        'online_schedule',
        'results',
    ];

    public const DISPLAY_KIND = 'carousel';

    public const HEARTBEAT_GAP_MINUTES = 15;

    public function isPreviewRequest(Request $request): bool
    {
        foreach (['preview', '_pv'] as $key) {
            $query = $request->query($key);
            if ($query !== null && $query !== '') {
                return true;
            }
            $body = $request->input($key);
            if ($body !== null && $body !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{success: bool, skipped?: bool, error?: string, status?: int}
     */
    public function recordOneLink(Request $request, int $eventId): array
    {
        if ($this->isPreviewRequest($request)) {
            return ['success' => true, 'skipped' => true];
        }

        if (! Event::query()->where('id', $eventId)->exists()) {
            return ['success' => false, 'error' => 'Event not found', 'status' => 400];
        }

        try {
            OneLinkAccess::create($this->accessAttributes($eventId));

            return ['success' => true];
        } catch (\Throwable $e) {
            Log::error('Failed to log one-link access', [
                'error' => $e->getMessage(),
                'event_id' => $eventId,
            ]);

            return ['success' => false, 'error' => 'Failed to log access', 'status' => 500];
        }
    }

    /**
     * @return array{success: bool, skipped?: bool, error?: string, status?: int}
     */
    public function recordSurface(Request $request, int $eventId, string $kind): array
    {
        if (! in_array($kind, self::SURFACE_KINDS, true)) {
            return ['success' => true, 'skipped' => true];
        }

        if ($this->isPreviewRequest($request)) {
            return ['success' => true, 'skipped' => true];
        }

        if (! Event::query()->where('id', $eventId)->exists()) {
            return ['success' => false, 'error' => 'Event not found', 'status' => 400];
        }

        try {
            SurfaceAccess::create(array_merge($this->accessAttributes($eventId), [
                'kind' => $kind,
            ]));

            return ['success' => true];
        } catch (\Throwable $e) {
            Log::error('Failed to log surface access', [
                'error' => $e->getMessage(),
                'event_id' => $eventId,
                'kind' => $kind,
            ]);

            return ['success' => false, 'error' => 'Failed to log access', 'status' => 500];
        }
    }

    /**
     * @return array{success: bool, skipped?: bool, error?: string, status?: int}
     */
    public function heartbeatDisplay(Request $request, int $eventId, string $deviceId): array
    {
        if (! preg_match('/^[0-9a-fA-F-]{36}$/', $deviceId)) {
            return ['success' => false, 'error' => 'device_id is invalid', 'status' => 400];
        }

        if ($this->isPreviewRequest($request)) {
            return ['success' => true, 'skipped' => true];
        }

        if (! Event::query()->where('id', $eventId)->exists()) {
            return ['success' => false, 'error' => 'Event not found', 'status' => 400];
        }

        $now = Carbon::now();

        try {
            $existing = DisplaySession::query()
                ->where('event', $eventId)
                ->where('device_id', $deviceId)
                ->where('kind', self::DISPLAY_KIND)
                ->where('last_seen', '>=', $now->copy()->subMinutes(self::HEARTBEAT_GAP_MINUTES))
                ->orderByDesc('id')
                ->first();

            if ($existing) {
                $existing->last_seen = $now;
                $existing->save();
            } else {
                DisplaySession::create([
                    'event' => $eventId,
                    'device_id' => $deviceId,
                    'kind' => self::DISPLAY_KIND,
                    'start' => $now,
                    'last_seen' => $now,
                ]);
            }

            return ['success' => true];
        } catch (\Throwable $e) {
            Log::error('Failed to record display heartbeat', [
                'error' => $e->getMessage(),
                'event_id' => $eventId,
            ]);

            return ['success' => false, 'error' => 'Failed to log access', 'status' => 500];
        }
    }

    /**
     * Only event and time: counts belong to events, nothing here may identify a person or a device.
     *
     * @return array<string, mixed>
     */
    private function accessAttributes(int $eventId): array
    {
        return [
            'event' => $eventId,
            'access_date' => Carbon::now()->toDateString(),
            'access_time' => Carbon::now(),
        ];
    }
}
