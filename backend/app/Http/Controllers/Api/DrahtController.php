<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FirstProgram;
use App\Models\RegionalPartner;
use App\Models\Team;
use App\Services\DrahtEventPlacement;
use App\Services\DrahtEventPlacementService;
use App\Services\DrahtPlanFollowUp;
use App\Services\DrahtProgramDetachService;
use App\Services\DrahtTeamEnrichmentService;
use App\Services\PlanGeneratorService;
use App\Services\EventPublicInfoService;
use App\Services\GeocodeService;
use App\Support\CountryCode;
use App\Support\DrahtScheduleData;
use App\Support\Finale;
use App\Support\ProgramCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DrahtController extends Controller
{
    public function makeDrahtCall($route)
    {
        $headers = ['DOLAPIKEY' => config('services.draht_api.key')];

        return Http::withHeaders($headers)->get(config('services.draht_api.base_url').$route);
    }

    /**
     * Make a POST request to DRAHT API
     */
    public function makeDrahtPostCall($route, array $data)
    {
        $headers = ['DOLAPIKEY' => config('services.draht_api.key')];

        return Http::withHeaders($headers)
            ->post(config('services.draht_api.base_url').$route, $data);
    }

    /**
     * Make a PUT request to DRAHT API
     */
    public function makeDrahtPutCall($route, array $data)
    {
        $headers = ['DOLAPIKEY' => config('services.draht_api.key')];

        return Http::withHeaders($headers)
            ->put(config('services.draht_api.base_url').$route, $data);
    }

    public function show(Event $event)
    {
        $data = $this->fetchScheduleData($event)['data'];

        // The map search can take seconds, so it runs after the response is sent.
        $address = trim((string) $data['address']);
        if ($event->country === null && $address !== '') {
            app()->terminating(fn () => $this->rememberCountry($event, app(GeocodeService::class)->countryOf($address)));
        }

        return response()->json($data);
    }

    /**
     * Same payload as show(), plus whether any DRAHT scheduledata HTTP call succeeded.
     * ok is true when the event has no draht_id (nothing to fetch) or at least one call returned JSON.
     *
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function fetchScheduleData(Event $event, bool $persistDetach = true): array
    {
        $event->loadMissing('programs.firstProgram');

        $mergedData = [
            'programs' => [],
            'address' => null,
            'country' => null,
            'contact' => null,
            'information' => null,
        ];

        $attempted = 0;
        $succeeded = 0;
        $detachedAny = false;
        $failedPrograms = [];
        $detachService = app(DrahtProgramDetachService::class);

        foreach ($event->programs as $row) {
            if (! $row->draht_id) {
                $mergedData['programs'][] = [
                    'first_program' => $row->first_program,
                    'name' => $row->name,
                    'sequence' => $row->sequence,
                    'draht_id' => null,
                    'scheduledata' => null,
                    'teams' => [],
                    'capacity' => 0,
                ];

                continue;
            }

            $attempted++;
            $payload = null;
            try {
                $res = $this->makeDrahtCall("/handson/events/{$row->draht_id}/scheduledata");
                $payload = $res->ok() ? $res->json() : null;
            } catch (\Throwable $e) {
                Log::warning('DRAHT scheduledata failed', [
                    'event_id' => $event->id,
                    'draht_id' => $row->draht_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $normalized = DrahtScheduleData::normalize(is_array($payload) ? $payload : null);

            if (is_array($payload) && $normalized['program_gone']) {
                if ($persistDetach) {
                    $detachService->detachProgram($event->id, (int) $row->first_program);
                }
                $detachedAny = true;

                continue;
            }

            if (is_array($payload)) {
                $succeeded++;
                $mergedData['address'] ??= $payload['address'] ?? null;
                $country = strtolower(trim((string) ($payload['country'] ?? '')));
                if ($country !== '' && empty($mergedData['country'])) {
                    $mergedData['country'] = $country;
                }
                $mergedData['contact'] ??= $this->formatContactData($payload['contact'] ?? null);
                $mergedData['information'] ??= $payload['information'] ?? null;
            } else {
                $failedPrograms[] = (int) $row->first_program;
            }

            $mergedData['programs'][] = [
                'first_program' => $row->first_program,
                'name' => $row->name,
                'sequence' => $row->sequence,
                'draht_id' => $row->draht_id,
                'scheduledata' => $normalized['scheduledata'],
                'teams' => $normalized['teams'],
                'capacity' => $normalized['capacity'],
            ];
        }

        if ($detachedAny) {
            $event->unsetRelation('programs');
        }
        // DRAHT does not send a country (December 2026), so the venue decides.
        $this->rememberCountry(
            $event,
            CountryCode::normalize($mergedData['country']) ?? CountryCode::fromVenue($mergedData['address'], $event->name)
        );

        if ($attempted > count($failedPrograms)) {
            app(EventPublicInfoService::class)->remember((int) $event->id, $mergedData, $failedPrograms);
        }

        return [
            'ok' => $attempted === 0 || $succeeded > 0,
            'data' => $mergedData,
        ];
    }

    /** An empty or unknown answer keeps the stored country. */
    private function rememberCountry(Event $event, ?string $country): void
    {
        $code = CountryCode::normalize($country);
        if ($code === null || $code === $event->country) {
            return;
        }

        Event::query()->whereKey($event->id)->update(['country' => $code]);
        $event->setAttribute('country', $code)->syncOriginalAttribute('country');
    }

    public function getAllRegions()
    {
        try {
            Log::info('Starting sync-draht-regions');

            $res = $this->makeDrahtCall('/handson/rp');

            if (! $res->ok()) {
                Log::error('Draht API call failed', [
                    'status' => $res->status(),
                    'body' => $res->body(),
                ]);

                return response()->json([
                    'error' => 'Failed to fetch regions from Draht API',
                    'status' => $res->status(),
                    'message' => $res->body(),
                ], 500);
            }

            $regions = $res->json();
            Log::info('Received regions from Draht API', ['count' => count($regions)]);

            // Get existing regional partners by dolibarr_id
            $existingRegions = RegionalPartner::whereIn('dolibarr_id', array_column($regions, 'id'))
                ->get()
                ->keyBy('dolibarr_id');

            $created = 0;
            $updated = 0;

            foreach ($regions as $r) {
                try {
                    $dolibarrId = $r['id'];

                    if ($existingRegions->has($dolibarrId)) {
                        // Update existing regional partner
                        $region = $existingRegions[$dolibarrId];
                        $region->name = $r['name'];
                        $region->region = $r['name'];
                        $region->save();
                        $updated++;
                        Log::info('Updated regional partner', ['id' => $region->id, 'name' => $r['name']]);
                    } else {
                        // Create new regional partner
                        $region = new RegionalPartner;
                        $region->name = $r['name'];
                        $region->dolibarr_id = $r['id'];
                        $region->region = $r['name'];
                        $region->save();
                        $created++;
                        Log::info('Created regional partner', ['id' => $region->id, 'name' => $r['name']]);
                    }
                } catch (\Exception $e) {
                    Log::error('Failed to save regional partner', [
                        'data' => $r,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::info('Sync completed successfully', ['created' => $created, 'updated' => $updated]);

            return response()->json([
                'status' => 200,
                'message' => 'Regions synced successfully',
                'created' => $created,
                'updated' => $updated,
                'total' => count($regions),
            ]);

        } catch (\Exception $e) {
            Log::error('Error in sync-draht-regions', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Internal server error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getAllEventsAndTeams(int $seasonId)
    {
        try {
            $response = $this->makeDrahtCall('/handson/flow/events');

            if (! $response->ok()) {
                Log::error('Failed to fetch events from Draht API', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return response()->json([
                    'error' => 'Failed to fetch events from Draht API',
                    'message' => 'HTTP '.$response->status().': '.$response->body(),
                ], 500);
            }

            ini_set('max_execution_time', 300);
            $eventsData = $response->json();

            if (! is_array($eventsData)) {
                Log::error('Invalid response format from Draht API', [
                    'response' => $eventsData,
                ]);

                return response()->json([
                    'error' => 'Invalid response format from Draht API',
                    'message' => 'Expected array but got '.gettype($eventsData),
                ], 500);
            }

            [$passthrough, $applications] = $this->partitionDrahtFeed($seasonId, $eventsData);
            $snapshotDates = [];
            foreach ($this->seasonEventSnapshots($seasonId) as $snapshot) {
                $snapshotDate = $snapshot['date'] ?? null;
                $snapshotDates[(int) $snapshot['id']] = is_string($snapshotDate) ? $snapshotDate : null;
            }
            $feedDrahtIds = [];
            foreach ($eventsData as $eventData) {
                if (is_array($eventData) && ! empty($eventData['id'])) {
                    $feedDrahtIds[] = (int) $eventData['id'];
                }
            }

            $icsEventIds = [];
            $touchedIds = [];
            $generateEventIds = [];
            DB::transaction(function () use ($seasonId, $passthrough, $applications, $feedDrahtIds, $snapshotDates, &$icsEventIds, &$touchedIds, &$generateEventIds) {
                foreach ($applications as $application) {
                    try {
                        $touchedIds = array_merge(
                            $touchedIds,
                            $this->applyDrahtPlacement(
                                $seasonId,
                                $application['placement'],
                                $application['raw'],
                                $feedDrahtIds,
                                $generateEventIds
                            )
                        );
                    } catch (\Exception $e) {
                        Log::error('Error regrouping events from Draht', [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                    }
                }

                $processedEventIds = [];
                $processedDrahtIds = [];
                $drahtIdsByEvent = [];
                $detachService = app(DrahtProgramDetachService::class);

                foreach ($passthrough as $eventData) {
                    try {
                        $date = (isset($eventData['date']) && $eventData['date'] != '') ? $eventData['date'] : '1970-01-01';
                        $enddate = (isset($eventData['enddate']) && $eventData['enddate'] != '') ? $eventData['enddate'] : '1970-01-01';

                        $regionalPartner = RegionalPartner::where('dolibarr_id', $eventData['region'])->first();
                        $firstProgram = (int) $eventData['first_program'];
                        $replacedHeader = false;

                        $existingEvent = Event::where('season', $seasonId)
                            ->whereHas('programs', function ($query) use ($eventData) {
                                $query->where('draht_id', $eventData['id']);
                            })
                            ->first();

                        $joinedExistingEvent = false;
                        if (! $existingEvent) {
                            $existingEvent = Event::where('regional_partner', $regionalPartner?->id)
                                ->where('date', $date)
                                ->where('season', $seasonId)
                                ->whereDoesntHave('programs', function ($query) use ($firstProgram) {
                                    $query->where('first_program', $firstProgram);
                                })
                                ->first();
                            $joinedExistingEvent = $existingEvent !== null;
                        }

                        if ($existingEvent) {
                            $storedLevel = $existingEvent->level !== null ? (int) $existingEvent->level : null;
                            $incomingLevel = isset($eventData['level']) && $eventData['level'] !== '' && $eventData['level'] !== null
                                ? (int) $eventData['level']
                                : null;
                            $header = app(DrahtEventPlacementService::class)->preferHigherLevel(
                                $storedLevel,
                                $existingEvent->name !== null ? (string) $existingEvent->name : null,
                                $incomingLevel,
                                isset($eventData['name']) && is_string($eventData['name']) && $eventData['name'] !== ''
                                    ? $eventData['name']
                                    : null,
                            );
                            $replacedHeader = $header['name'] !== $existingEvent->name || $header['level'] !== $storedLevel;
                            $existingEvent->update([
                                'name' => $header['name'],
                                'date' => $date,
                                'enddate' => $enddate,
                                'days' => Finale::daysForLevel($header['level']),
                                'regional_partner' => $regionalPartner?->id ?? $existingEvent->regional_partner,
                                'level' => $header['level'],
                            ]);
                            $event = $existingEvent;
                            $isNewEvent = false;
                        } else {
                            $event = Event::create([
                                'name' => $eventData['name'] ?? null,
                                'date' => $date,
                                'enddate' => $enddate,
                                'season' => $seasonId,
                                'days' => Finale::daysForLevel($eventData['level'] ?? null),
                                'regional_partner' => $regionalPartner?->id,
                                'level' => $eventData['level'] ?? null,
                            ]);
                            $isNewEvent = true;
                        }

                        ProgramCatalog::upsertDrahtProgram(
                            $event,
                            $firstProgram,
                            (int) $eventData['id'],
                            isset($eventData['contao_id']) ? (int) $eventData['contao_id'] : null
                        );

                        if ($joinedExistingEvent) {
                            $generateEventIds[] = (int) $event->id;
                        }

                        // Link and QR code only after the program is attached: pushing the
                        // link back to DRAHT needs the draht_id to exist.
                        try {
                            $publishController = app(\App\Http\Controllers\Api\PublishController::class);
                            $hadLink = ! empty($event->link);

                            // A higher level that joins after the link exists has to rebuild it.
                            if ($replacedHeader && $hadLink) {
                                $publishController->regenerateLinkAndQRcode($event->id, tryCalendarRebuild: false);
                            } else {
                                $publishController->linkAndQRcode($event->id, tryCalendarRebuild: false);
                            }

                            if ($hadLink) {
                                // Event already had its link; this program is new to it.
                                $publishController->pushLinkToDraht($event->refresh(), (int) $eventData['id']);
                            }

                            if ($isNewEvent) {
                                Log::info("Automatically generated link and QR code for new event {$event->id}");
                            }
                        } catch (\Exception $e) {
                            Log::error("Failed to auto-generate link and QR code for event {$event->id}", [
                                'error' => $e->getMessage(),
                            ]);
                            // Don't fail the entire process if link generation fails
                        }

                        $processedEventIds[] = $event->id;
                        $processedDrahtIds[] = $eventData['id'];
                        $icsEventIds[] = $event->id;
                        $drahtIdsByEvent[$event->id] ??= [];
                        $drahtIdsByEvent[$event->id][] = (int) $eventData['id'];
                        if (isset($eventData['teams']) && is_array($eventData['teams'])) {
                            $existingTeams = Team::where('event', $event->id)
                                ->get()
                                ->keyBy('team_number_hot');

                            $processedTeamNumbers = [];

                            foreach ($eventData['teams'] as $teamData) {
                                $teamNumberHot = $teamData['team_number_hot'] ?? null;

                                if ($teamNumberHot === null) {
                                    Log::warning('Skipping team without team_number_hot', [
                                        'event_id' => $event->id,
                                        'team_data' => $teamData,
                                    ]);

                                    continue;
                                }

                                $processedTeamNumbers[] = $teamNumberHot;

                                $existingTeam = $existingTeams->get($teamNumberHot);

                                if ($existingTeam) {
                                    $existingTeam->update([
                                        'name' => $teamData['name'],
                                        'location' => $teamData['location'] ?? null,
                                        'organization' => $teamData['organization'] ?? null,
                                        'first_program' => $teamData['first_program'] ?? $existingTeam->first_program,
                                    ]);
                                } else {
                                    Team::create([
                                        'event' => $event->id,
                                        'name' => $teamData['name'],
                                        'team_number_hot' => $teamNumberHot,
                                        'first_program' => $teamData['first_program'] ?? $firstProgram,
                                        'location' => $teamData['location'] ?? null,
                                        'organization' => $teamData['organization'] ?? null,
                                    ]);
                                }
                            }
                        }
                    } catch (\Exception $e) {
                        Log::error('Error processing event from Draht', [
                            'event_data' => $eventData,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);

                        continue;
                    }
                }

                $feedSet = array_fill_keys($feedDrahtIds, true);
                foreach (array_keys($drahtIdsByEvent) as $eventId) {
                    $present = DB::table('event_program')
                        ->where('event', $eventId)
                        ->whereNotNull('draht_id')
                        ->pluck('draht_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                    $active = array_values(array_filter($present, fn (int $id) => isset($feedSet[$id])));
                    $detachedPrograms = $detachService->detachStaleByDrahtIds((int) $eventId, $active);
                    if ($detachedPrograms !== [] && Event::whereKey((int) $eventId)->exists()) {
                        $generateEventIds[] = (int) $eventId;
                    }
                }

                $followUp = app(DrahtPlanFollowUp::class);
                foreach ($applications as $application) {
                    foreach ($application['placement']->updates as $update) {
                        $eventId = (int) $update['id'];
                        if (! Event::whereKey($eventId)->exists()) {
                            continue;
                        }
                        $decision = $followUp->decide(
                            $snapshotDates[$eventId] ?? null,
                            isset($update['date']) ? (string) $update['date'] : null,
                            false
                        );
                        if ($decision['shiftDays'] === 0) {
                            continue;
                        }
                        foreach (DB::table('plan')->where('event', $eventId)->pluck('id') as $planId) {
                            $followUp->shiftPlan((int) $planId, $decision['shiftDays']);
                        }
                    }
                    foreach ($application['placement']->touchedIds as $eventId) {
                        if (Event::whereKey((int) $eventId)->exists()) {
                            $generateEventIds[] = (int) $eventId;
                        }
                    }
                }
            });

            $enrichmentService = app(DrahtTeamEnrichmentService::class);
            foreach (array_unique(array_merge($icsEventIds, $touchedIds)) as $eventId) {
                $event = Event::find($eventId);
                if ($event) {
                    $enrichmentService->enrichEvent($event);
                }
            }

            $this->recalculateTouchedEventLinks($touchedIds);
            $this->queueDrahtPlanGenerates($generateEventIds);

            return response()->json(['status' => 200, 'message' => 'Events and teams synced successfully']);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::error('Connection error while fetching events from Draht API', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'Connection error',
                'message' => 'Could not connect to Draht API: '.$e->getMessage(),
            ], 500);
        } catch (\Exception $e) {
            Log::error('Error in getAllEventsAndTeams', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Internal server error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Split the feed into partners whose dates still match FLOW, and partners
     * that need a regroup. Rows that cannot be placed stay on the old path.
     *
     * @param  list<mixed>  $eventsData
     * @return array{0: list<array<string, mixed>>, 1: list<array{placement: DrahtEventPlacement, raw: array<int, array<string, mixed>>}>}
     */
    private function partitionDrahtFeed(int $seasonId, array $eventsData): array
    {
        $regionIds = [];
        foreach ($eventsData as $eventData) {
            if (! is_array($eventData) || ! isset($eventData['region']) || $eventData['region'] === '') {
                continue;
            }
            $regionIds[] = $eventData['region'];
        }

        $partners = $regionIds === []
            ? collect()
            : RegionalPartner::query()->whereIn('dolibarr_id', array_unique($regionIds))->get()->keyBy('dolibarr_id');
        $sequences = FirstProgram::query()->pluck('sequence', 'id');
        $snapshots = $this->seasonEventSnapshots($seasonId);

        $passthrough = [];
        $groups = [];
        foreach ($eventsData as $eventData) {
            if (! is_array($eventData) || empty($eventData['id']) || empty($eventData['first_program'])) {
                if (is_array($eventData)) {
                    $passthrough[] = $eventData;
                }

                continue;
            }

            $partner = $partners->get($eventData['region'] ?? null);
            $partnerId = $partner?->id !== null ? (int) $partner->id : null;
            $key = $partnerId === null ? 'none' : (string) $partnerId;
            $groups[$key]['raw'][(int) $eventData['id']] = $eventData;
            $groups[$key]['feed'][] = [
                'draht_id' => (int) $eventData['id'],
                'first_program' => (int) $eventData['first_program'],
                'sequence' => (int) ($sequences[(int) $eventData['first_program']] ?? $eventData['first_program']),
                'date' => $eventData['date'] ?? null,
                'name' => $eventData['name'] ?? null,
                'level' => $eventData['level'] ?? null,
                'regional_partner' => $partnerId,
            ];
        }

        $placementService = app(DrahtEventPlacementService::class);
        $applications = [];
        foreach ($groups as $group) {
            $decision = $placementService->place($seasonId, $group['feed'], $snapshots);
            if (! $decision->regroup) {
                foreach ($group['raw'] as $row) {
                    $passthrough[] = $row;
                }

                continue;
            }

            $applications[] = [
                'placement' => $decision,
                'raw' => $group['raw'],
            ];
        }

        return [$passthrough, $applications];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function seasonEventSnapshots(int $seasonId): array
    {
        return Event::query()
            ->where('season', $seasonId)
            ->with('programs.firstProgram')
            ->get()
            ->map(function (Event $event) use ($seasonId) {
                $date = $event->date;
                if ($date instanceof \DateTimeInterface) {
                    $date = $date->format('Y-m-d');
                }

                return [
                    'id' => (int) $event->id,
                    'date' => $date,
                    'season' => $seasonId,
                    'regional_partner' => $event->regional_partner !== null ? (int) $event->regional_partner : null,
                    'level' => $event->level !== null ? (int) $event->level : null,
                    'programs' => $event->programs->map(fn ($program) => [
                        'draht_id' => $program->draht_id ? (int) $program->draht_id : null,
                        'first_program' => (int) $program->first_program,
                        'sequence' => (int) ($program->sequence ?? $program->first_program),
                    ])->all(),
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawByDraht
     * @param  list<int>  $feedDrahtIds
     * @return list<int>
     */
    private function applyDrahtPlacement(int $seasonId, DrahtEventPlacement $placement, array $rawByDraht, array $feedDrahtIds, array &$generateEventIds): array
    {
        $created = [];
        foreach ($placement->creates as $create) {
            $event = Event::create([
                'name' => $create['name'],
                'date' => $create['date'],
                'season' => $seasonId,
                'days' => Finale::daysForLevel($create['level']),
                'regional_partner' => $create['regional_partner'],
                'level' => $create['level'],
            ]);
            $created[$create['key']] = (int) $event->id;
        }

        foreach ($placement->updates as $update) {
            $event = Event::find($update['id']);
            if (! $event) {
                continue;
            }
            $level = $update['level'] ?? $event->level;
            $event->update([
                'name' => $update['name'] ?? $event->name,
                'date' => $update['date'],
                'regional_partner' => $update['regional_partner'] ?? $event->regional_partner,
                'level' => $level,
                'days' => Finale::daysForLevel($level),
            ]);
        }

        foreach ($placement->targets as $drahtId => $target) {
            $eventId = is_int($target) ? $target : ($created[$target] ?? null);
            $raw = $rawByDraht[(int) $drahtId] ?? null;
            if ($eventId === null || ! is_array($raw)) {
                continue;
            }
            $this->moveDrahtProgram($seasonId, (int) $drahtId, (int) $eventId, $raw);
        }

        foreach ($placement->targets as $drahtId => $target) {
            $eventId = is_int($target) ? $target : ($created[$target] ?? null);
            $raw = $rawByDraht[(int) $drahtId] ?? null;
            if ($eventId === null || ! is_array($raw) || ! isset($raw['teams']) || ! is_array($raw['teams'])) {
                continue;
            }
            $this->upsertProgramTeams((int) $eventId, (int) ($raw['first_program'] ?? 0), $raw['teams']);
        }

        if ($placement->deleteIds !== []) {
            Event::whereIn('id', $placement->deleteIds)->delete();
        }

        $detachService = app(DrahtProgramDetachService::class);
        $feedSet = array_fill_keys($feedDrahtIds, true);
        $touched = [];
        foreach (array_unique(array_merge($placement->touchedIds, array_values($created))) as $eventId) {
            $eventId = (int) $eventId;
            if (! Event::whereKey($eventId)->exists()) {
                continue;
            }

            $present = DB::table('event_program')
                ->where('event', $eventId)
                ->whereNotNull('draht_id')
                ->pluck('draht_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $active = array_values(array_filter($present, fn (int $id) => isset($feedSet[$id])));
            $detachedPrograms = $detachService->detachStaleByDrahtIds($eventId, $active);

            if ((int) DB::table('event_program')->where('event', $eventId)->count() < 1) {
                Event::whereKey($eventId)->delete();

                continue;
            }

            if ($detachedPrograms !== []) {
                $generateEventIds[] = $eventId;
            }

            $touched[] = $eventId;
        }

        return $touched;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function moveDrahtProgram(int $seasonId, int $drahtId, int $targetEventId, array $raw): void
    {
        $firstProgram = (int) ($raw['first_program'] ?? 0);
        $contaoId = isset($raw['contao_id']) ? (int) $raw['contao_id'] : null;

        $existing = DB::table('event_program as ep')
            ->join('event as e', 'e.id', '=', 'ep.event')
            ->where('e.season', $seasonId)
            ->where('ep.draht_id', $drahtId)
            ->first(['ep.id', 'ep.event', 'ep.first_program']);

        if ($existing && (int) $existing->event !== $targetEventId) {
            DB::table('team')
                ->where('event', $existing->event)
                ->where('first_program', $existing->first_program)
                ->update([
                    'event' => $targetEventId,
                    'first_program' => $firstProgram,
                ]);
            DB::table('event_program')->where('id', $existing->id)->update([
                'event' => $targetEventId,
                'first_program' => $firstProgram,
                'contao_id' => $contaoId,
            ]);

            return;
        }

        $event = Event::find($targetEventId);
        if (! $event) {
            return;
        }

        ProgramCatalog::upsertDrahtProgram($event, $firstProgram, $drahtId, $contaoId);
    }

    /**
     * @param  list<array<string, mixed>>  $teams
     */
    private function upsertProgramTeams(int $eventId, int $firstProgram, array $teams): void
    {
        foreach ($teams as $teamData) {
            if (! is_array($teamData)) {
                continue;
            }

            try {
                $teamNumberHot = $teamData['team_number_hot'] ?? null;
                if ($teamNumberHot === null) {
                    Log::warning('Skipping team without team_number_hot', [
                        'event_id' => $eventId,
                        'team_data' => $teamData,
                    ]);

                    continue;
                }

                $programId = (int) ($teamData['first_program'] ?? $firstProgram);
                $existingTeam = Team::where('event', $eventId)
                    ->where('first_program', $programId)
                    ->where('team_number_hot', $teamNumberHot)
                    ->first();

                if ($existingTeam) {
                    $existingTeam->update([
                        'name' => $teamData['name'],
                        'location' => $teamData['location'] ?? null,
                        'organization' => $teamData['organization'] ?? null,
                        'first_program' => $programId,
                    ]);

                    continue;
                }

                Team::create([
                    'event' => $eventId,
                    'name' => $teamData['name'],
                    'team_number_hot' => $teamNumberHot,
                    'first_program' => $programId,
                    'location' => $teamData['location'] ?? null,
                    'organization' => $teamData['organization'] ?? null,
                ]);
            } catch (\Exception $e) {
                Log::error('Error saving team from Draht', [
                    'event_id' => $eventId,
                    'team_data' => $teamData,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  list<int>  $eventIds
     */
    private function queueDrahtPlanGenerates(array $eventIds): void
    {
        $followUp = app(DrahtPlanFollowUp::class);
        $generator = app(PlanGeneratorService::class);

        foreach (array_unique($eventIds) as $eventId) {
            $eventId = (int) $eventId;
            if ($eventId < 1 || ! Event::whereKey($eventId)->exists()) {
                continue;
            }

            $plans = DB::table('plan')->where('event', $eventId)->get(['id', 'locked']);
            foreach ($plans as $plan) {
                $planId = (int) $plan->id;
                try {
                    if ((bool) $plan->locked) {
                        Log::info('DRAHT sync skipped generate for locked plan', [
                            'event_id' => $eventId,
                            'plan_id' => $planId,
                        ]);

                        continue;
                    }

                    $support = $generator->isSupported($planId);
                    if (! ($support['supported'] ?? false)) {
                        Log::warning('DRAHT sync skipped plan generate', [
                            'event_id' => $eventId,
                            'plan_id' => $planId,
                            'error' => $support['error'] ?? null,
                        ]);

                        continue;
                    }

                    $followUp->deleteMatchesForDetachedPrograms($planId, $eventId);
                    $generator->prepare($planId, 'job');
                    $generator->dispatchJob($planId);
                } catch (\Throwable $e) {
                    Log::error('DRAHT sync failed to queue plan generate', [
                        'event_id' => $eventId,
                        'plan_id' => $planId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * @param  list<int>  $eventIds
     */
    private function recalculateTouchedEventLinks(array $eventIds): void
    {
        $publish = app(PublishController::class);
        $calendar = app(\App\Services\CalendarFeedService::class);

        foreach (array_unique($eventIds) as $eventId) {
            $eventId = (int) $eventId;
            if ($eventId < 1 || ! Event::whereKey($eventId)->exists()) {
                continue;
            }

            try {
                $response = $publish->regenerateLinkAndQRcode($eventId, false);
                if ($response->getStatusCode() >= 400) {
                    Log::error('Failed to recalculate public link after DRAHT regroup', [
                        'event_id' => $eventId,
                        'status' => $response->getStatusCode(),
                        'body' => $response->getContent(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Failed to recalculate public link after DRAHT regroup', [
                    'event_id' => $eventId,
                    'error' => $e->getMessage(),
                ]);
            }

            $calendar->markStale($eventId);
        }
    }

    /**
     * Update the public link in DRAHT for an event
     *
     * @param  int  $drahtEventId  The DRAHT event ID
     * @param  string  $link  The public link URL
     * @return bool True if successful, false otherwise
     */
    public function updateEventLink(int $drahtEventId, string $link): bool
    {
        try {
            $response = $this->makeDrahtPostCall(
                "/handson/planner/setplanlink/{$drahtEventId}",
                ['data' => ['link' => $link]]
            );

            if ($response->ok()) {
                Log::info("Successfully updated link in DRAHT for event {$drahtEventId}", [
                    'link' => $link,
                ]);

                return true;
            } else {
                Log::error("Failed to update link in DRAHT for event {$drahtEventId}", [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'link' => $link,
                ]);

                return false;
            }
        } catch (\Exception $e) {
            Log::error("Exception while updating link in DRAHT for event {$drahtEventId}", [
                'error' => $e->getMessage(),
                'link' => $link,
            ]);

            return false;
        }
    }

    /**
     * Get regional partners for a user from Draht API
     *
     * @param  int  $dolibarrId  The user's dolibarr_id
     * @return array Array of regional partner dolibarr_ids
     */
    public function getUserRegionalPartners(int $dolibarrId): array
    {
        try {
            $response = $this->makeDrahtCall("/handson/contact/{$dolibarrId}/regionalpartner");

            if (! $response->ok()) {
                Log::warning('Failed to fetch regional partners for user', [
                    'dolibarr_id' => $dolibarrId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [];
            }

            $data = $response->json();

            // Handle different response formats
            if (is_array($data)) {
                // If it's an array of IDs
                if (isset($data[0]) && is_numeric($data[0])) {
                    return $data;
                }
                // If it's an array of objects with 'id' field
                if (isset($data[0]) && is_array($data[0]) && isset($data[0]['id'])) {
                    return array_column($data, 'id');
                }
                // If it's a single object with 'id' field
                if (isset($data['id'])) {
                    return [$data['id']];
                }
            }

            Log::warning('Unexpected response format from Draht API for user regional partners', [
                'dolibarr_id' => $dolibarrId,
                'response' => $data,
            ]);

            return [];
        } catch (\Exception $e) {
            Log::error('Exception while fetching regional partners for user', [
                'dolibarr_id' => $dolibarrId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [];
        }
    }

    /**
     * Sync user-regional partner relations from Draht API
     *
     * @param  \App\Models\User  $user  The user to sync
     * @return bool True if sync was successful, false otherwise
     */
    public function syncUserRegionalPartners(\App\Models\User $user): bool
    {
        if (! $user->dolibarr_id) {
            Log::info('Skipping regional partner sync - user has no dolibarr_id', [
                'user_id' => $user->id,
                'subject' => $user->subject,
            ]);

            return false;
        }

        try {
            $regionalPartnerIds = $this->getUserRegionalPartners($user->dolibarr_id);
            $sourceDraht = \App\Support\FlowAccess::SOURCE_DRAHT;
            $sourceManual = \App\Support\FlowAccess::SOURCE_MANUAL;

            // Only Draht-sourced links are managed here. Manual FLOW grants stay untouched.
            if (empty($regionalPartnerIds)) {
                Log::info('No regional partners found for user in Draht', [
                    'user_id' => $user->id,
                    'dolibarr_id' => $user->dolibarr_id,
                ]);
                DB::table('user_regional_partner')
                    ->where('user', $user->id)
                    ->where('source', $sourceDraht)
                    ->delete();

                return true;
            }

            $regionalPartners = RegionalPartner::whereIn('dolibarr_id', $regionalPartnerIds)->get();

            if ($regionalPartners->isEmpty()) {
                Log::warning('Regional partners not found in database', [
                    'user_id' => $user->id,
                    'dolibarr_ids' => $regionalPartnerIds,
                ]);

                return false;
            }

            $targetRelations = $regionalPartners->pluck('id')->map(fn ($id) => (int) $id)->all();

            $currentDraht = DB::table('user_regional_partner')
                ->where('user', $user->id)
                ->where('source', $sourceDraht)
                ->pluck('regional_partner')
                ->map(fn ($id) => (int) $id)
                ->all();

            $currentManual = DB::table('user_regional_partner')
                ->where('user', $user->id)
                ->where('source', $sourceManual)
                ->pluck('regional_partner')
                ->map(fn ($id) => (int) $id)
                ->all();

            $toRemove = array_diff($currentDraht, $targetRelations);
            if (! empty($toRemove)) {
                DB::table('user_regional_partner')
                    ->where('user', $user->id)
                    ->where('source', $sourceDraht)
                    ->whereIn('regional_partner', $toRemove)
                    ->delete();
                Log::info('Removed Draht regional partner relations', [
                    'user_id' => $user->id,
                    'removed' => array_values($toRemove),
                ]);
            }

            $toAdd = array_diff($targetRelations, $currentDraht, $currentManual);
            if (! empty($toAdd)) {
                $insertData = array_map(function ($rpId) use ($user, $sourceDraht) {
                    return [
                        'user' => $user->id,
                        'regional_partner' => $rpId,
                        'source' => $sourceDraht,
                        'can_flow' => true,
                        'can_scor' => true,
                        'can_scor_referee' => true,
                        'can_scor_jury' => true,
                        'can_scor_admin' => true,
                        'granted_at' => now(),
                        'granted_by' => null,
                    ];
                }, $toAdd);

                DB::table('user_regional_partner')->insert($insertData);
                Log::info('Added Draht regional partner relations', [
                    'user_id' => $user->id,
                    'added' => array_values($toAdd),
                ]);
            }

            // If Draht confirms a previously manual grant, mark it as Draht-owned
            $toPromote = array_intersect($targetRelations, $currentManual);
            if (! empty($toPromote)) {
                DB::table('user_regional_partner')
                    ->where('user', $user->id)
                    ->where('source', $sourceManual)
                    ->whereIn('regional_partner', $toPromote)
                    ->update([
                        'source' => $sourceDraht,
                        'can_flow' => true,
                        'can_scor' => true,
                        'can_scor_referee' => true,
                        'can_scor_jury' => true,
                        'can_scor_admin' => true,
                        'granted_by' => null,
                    ]);
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to sync user regional partners', [
                'user_id' => $user->id,
                'dolibarr_id' => $user->dolibarr_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    /**
     * Get people data (players and coaches) for a DRAHT event
     *
     * @param  int  $drahtEventId  The DRAHT event ID
     * @return \Illuminate\Http\JsonResponse
     */
    public function getPeople(int $drahtEventId)
    {
        try {
            $response = $this->makeDrahtCall("/handson/flow/{$drahtEventId}/people");

            if (! $response->ok()) {
                Log::error('Failed to fetch people data from DRAHT API', [
                    'draht_event_id' => $drahtEventId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return response()->json([
                    'error' => 'Failed to fetch people data from DRAHT API',
                    'status' => $response->status(),
                ], $response->status());
            }

            $peopleData = $response->json();

            return response()->json($peopleData);
        } catch (\Exception $e) {
            Log::error('Exception while fetching people data from DRAHT API', [
                'draht_event_id' => $drahtEventId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Internal server error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Replace the team members of a DRAHT team (addressed by DRAHT event id + team ref).
     *
     * @param  list<array{firstname: string, name: string, gender: string, birthday: ?string}>  $players
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message: ?string}
     */
    public function putTeamPlayers(int $drahtEventId, int $teamNumberHot, array $players): array
    {
        try {
            $response = $this->makeDrahtPutCall(
                "/handson/flow/{$drahtEventId}/teams/{$teamNumberHot}/players",
                ['players' => $players]
            );
        } catch (\Throwable $e) {
            Log::error('Exception while updating team players in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'team_number_hot' => $teamNumberHot,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 502, 'data' => null, 'message' => null];
        }

        if (! $response->ok()) {
            Log::error('Failed to update team players in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'team_number_hot' => $teamNumberHot,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $message = $response->json('error.message') ?? $response->json('message');

            return [
                'ok' => false,
                'status' => $response->status(),
                'data' => null,
                'message' => is_string($message) ? $message : null,
            ];
        }

        $data = $response->json();

        return ['ok' => true, 'status' => 200, 'data' => is_array($data) ? $data : null, 'message' => null];
    }

    /**
     * Rename a DRAHT team (addressed by DRAHT event id + team ref).
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message: ?string}
     */
    public function putTeamName(int $drahtEventId, int $teamNumberHot, string $name): array
    {
        try {
            $response = $this->makeDrahtPutCall(
                "/handson/flow/{$drahtEventId}/teams/{$teamNumberHot}/name",
                ['name' => $name]
            );
        } catch (\Throwable $e) {
            Log::error('Exception while renaming team in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'team_number_hot' => $teamNumberHot,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 502, 'data' => null, 'message' => null];
        }

        if (! $response->ok()) {
            Log::error('Failed to rename team in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'team_number_hot' => $teamNumberHot,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $message = $response->json('error.message') ?? $response->json('message');

            return [
                'ok' => false,
                'status' => $response->status(),
                'data' => null,
                'message' => is_string($message) ? $message : null,
            ];
        }

        $data = $response->json();

        return ['ok' => true, 'status' => 200, 'data' => is_array($data) ? $data : null, 'message' => null];
    }

    /**
     * Set the team-data deadline on a DRAHT event (Y-m-d). Mail is sent by FLOW when `changed` is true.
     *
     * @return array{ok: bool, status: int, data: array<string, mixed>|null, message: ?string}
     */
    public function putTeamDataDeadline(int $drahtEventId, string $deadline, ?string $answersDeadline = null): array
    {
        $body = ['deadline' => $deadline];
        if ($answersDeadline !== null) {
            $body['answers_deadline'] = $answersDeadline;
        }
        try {
            $response = $this->makeDrahtPutCall(
                "/handson/flow/{$drahtEventId}/team-data-deadline",
                $body
            );
        } catch (\Throwable $e) {
            Log::error('Exception while updating team data deadline in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 502, 'data' => null, 'message' => null];
        }

        if (! $response->ok()) {
            Log::error('Failed to update team data deadline in DRAHT', [
                'draht_event_id' => $drahtEventId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $message = $response->json('error.message') ?? $response->json('message');

            return [
                'ok' => false,
                'status' => $response->status(),
                'data' => null,
                'message' => is_string($message) ? $message : null,
            ];
        }

        $data = $response->json();

        return ['ok' => true, 'status' => 200, 'data' => is_array($data) ? $data : null, 'message' => null];
    }

    /**
     * Get coordinates of all the teams of a given event
     *
     * @param  int  $event
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTeamsCoordinates(Event $event)
    {
        $event->loadMissing('programs');
        $points = [];

        foreach ($event->programs as $program) {
            $drahtId = $program->draht_id;
            if (! $drahtId) {
                continue;
            }

            try {
                $response = $this->makeDrahtCall("/handson/teams/{$drahtId}/locations");
            } catch (\Throwable $e) {
                Log::warning('DRAHT team locations failed', [
                    'event_id' => $event->id,
                    'draht_id' => $drahtId,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            if (! $response->ok()) {
                Log::warning('DRAHT team locations failed', [
                    'event_id' => $event->id,
                    'draht_id' => $drahtId,
                    'status' => $response->status(),
                ]);
                continue;
            }

            $locations = $response->json();
            if (! is_array($locations)) {
                continue;
            }

            foreach ($locations as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $coord = $row['coord'] ?? null;
                if (! is_array($coord) || ! array_key_exists('lat', $coord) || ! array_key_exists('lon', $coord)) {
                    continue;
                }
                if ($coord['lat'] === null || $coord['lon'] === null) {
                    continue;
                }
                $name = $row['name'] ?? '';
                $points[] = [
                    'program_id' => (int) $program->first_program,
                    'name' => is_string($name) ? $name : '',
                    'coord' => $coord,
                ];
            }
        }

        return response()->json($points);
    }

    /**
     * Format contact data for frontend consumption
     */
    private function formatContactData($contactData)
    {
        if (! $contactData) {
            return [];
        }

        // If it's already an array, return it
        if (is_array($contactData)) {
            return $contactData;
        }

        // If it's a serialized string, unserialize it
        if (is_string($contactData)) {
            $unserialized = @unserialize($contactData);
            if ($unserialized && is_array($unserialized)) {
                return $unserialized;
            }
        }

        return [];
    }
}
