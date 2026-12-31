<?php

namespace App\Http\Controllers\Api;

use App\Export\Rooms\RoomUsageSpreadsheetSource;
use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FirstProgram;
use App\Models\MRoomType;
use App\Models\MRoomTypeGroup;
use App\Models\Plan;
use App\Models\Room;
use App\Models\Team;
use App\Services\EventAttentionService;
use App\Services\PdfDownloadRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;


class RoomController extends Controller
{
    public function exportXlsx(Event $event)
    {
        app(PdfDownloadRecorder::class)->record((int) $event->id, 'excel_rooms');

        return SpreadsheetResponse::download((new RoomUsageSpreadsheetSource($event))->document());
    }

    public function index(Event $event)
    {
        // Räume inkl. normaler Typen laden
        $rooms = Room::where('event', $event->id)
            ->with('roomTypes')
            ->orderBy('sequence')
            ->orderBy('name') // Fallback ordering
            ->get();

        // Plan-ID zum Event holen
        $plan = DB::table('plan')->where('event', $event->id)->value('id');

        if ($plan) {
            // Extra-Blocks gruppiert nach room_id laden
            $extraBlocksByRoom = DB::table('extra_block')
                ->where('plan', $plan)
                ->select('id', 'name', 'room', 'first_program')
                ->whereNotNull('room')
                ->get()
                ->groupBy('room');
            
            // Log::debug('Extra blocks by room', $extraBlocksByRoom->toArray());

            } else {

            // log('No plan found for event '.$event->id);
            $extraBlocksByRoom = collect();
        }

        // Räume erweitern um zugehörige extra_blocks
        $rooms->transform(function ($room) use ($extraBlocksByRoom) {
            $room->extra_blocks = $extraBlocksByRoom->get($room->id, collect())->values();
            return $room;
        });

        // Ensure roomTypes relationship is loaded and accessible
        $rooms->load('roomTypes');

        // log::alert('Rooms with extra blocks', $rooms->toArray());

        return response()->json([
            'rooms' => $rooms,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'event' => 'required|exists:event,id',
            'navigation_instruction' => 'nullable|string|max:255',
            'is_accessible' => 'boolean',
        ]);

        // Get next sequence number for this event
        $nextSequence = $this->getNextRoomSequence($validated['event']);

        $room = Room::create([
            'name' => $validated['name'],
            'event' => $validated['event'],
            'navigation_instruction' => $validated['navigation_instruction'],
            'sequence' => $nextSequence,
            'is_accessible' => $validated['is_accessible'] ?? true,
        ]);

        // Update attention status after creating room
        app(EventAttentionService::class)->updateEventAttentionStatus($validated['event']);

        return response()->json($room, 201);
    }

    public function update(Request $request, Room $room)
    {
        $room->update($request->validate([
            'name' => 'sometimes|required|string|max:100',
            'navigation_instruction' => 'sometimes|nullable|string|max:255',
            'is_accessible' => 'sometimes|boolean',
        ]));
        
        // Update attention status after room update
        app(EventAttentionService::class)->updateEventAttentionStatus($room->event);
        
        return response()->json($room);
    }

    public function destroy(Room $room)
    {
        $eventId = $room->event;
        
        DB::transaction(function () use ($room) {
            DB::table('team_plan')
                ->where('room', $room->id)
                ->update(['room' => null]);

            DB::table('extra_block')
                ->where('room', $room->id)
                ->update(['room' => null]);

            $room->delete();
        });

        // Update attention status after deleting room
        app(EventAttentionService::class)->updateEventAttentionStatus($eventId);

        return response()->json();
    }

    public function assignRoomType(Request $request, Room $room)
    {
        $validated = $request->validate([
            'type_id' => 'required|integer',
            'room_id' => ['nullable', 'integer', $this->roomOfEvent($request->input('event'))],
            'event' => 'required|integer|exists:event,id',
            'extra_block' => 'required|boolean', // 🔹 NEU
        ]);

        // Log::debug('Assign request', $validated);

        if (!$validated['extra_block']) {
            // 🔹 Normaler Raum-Typ → Beziehung in Pivot-Tabelle
            $type = \App\Models\MRoomType::findOrFail($validated['type_id']);

            DB::table('room_type_room')
                ->where('room_type', $validated['type_id'])
                ->where('event', $validated['event'])
                ->delete();

            if ($validated['room_id']) {
                DB::table('room_type_room')->insert([
                    'room_type' => $type->id,
                    'room' => $validated['room_id'],
                    'event' => $validated['event'],
                ]);
            }

            // Log::info("Assigned normal room type {$type->id} to room {$validated['room_id']} (event {$validated['event']})");
        } 
        else {
            // 🔹 Extra Block → direktes Update in Tabelle `extra_block`
            $block = \App\Models\ExtraBlock::query()
                ->whereIn('plan', Plan::query()->where('event', $validated['event'])->select('id'))
                ->findOrFail($validated['type_id']);

            $block->room = $validated['room_id'] ?? null;
            $block->save();

            // Log::info("Assigned extra block {$block->id} to room {$validated['room_id']}");
        }

        // Update attention status after room type assignment
        app(EventAttentionService::class)->updateEventAttentionStatus($validated['event']);

        return response()->json(['success' => true]);
    }

    public function assignTeam(Request $request)
    {
        $teamOfEvent = Rule::exists('team', 'id')->where('event', $request->input('event'));
        $validated = $request->validate([
            // Pages opened before an update still send a single team.
            'team_id' => ['required_without:team_ids', 'integer', $teamOfEvent],
            'team_ids' => 'required_without:team_id|array|min:1',
            'team_ids.*' => ['integer', $teamOfEvent],
            'room_id' => ['nullable', 'integer', $this->roomOfEvent($request->input('event'))],
            'event' => 'required|integer|exists:event,id',
        ]);

        $plan = Plan::where('event', $validated['event'])->firstOrFail();
        $teamIds = $validated['team_ids'] ?? [$validated['team_id']];
        $programIds = Team::query()->whereIn('id', $teamIds)->distinct()->pluck('first_program');

        foreach ($programIds as $programId) {
            app(PlanController::class)->syncTeamPlanForProgram(
                (int) $plan->id,
                (int) $validated['event'],
                (int) $programId,
            );
        }

        DB::table('team_plan')
            ->whereIn('team', $teamIds)
            ->where('plan', $plan->id)
            ->update(['room' => $validated['room_id']]);

        // Update attention status after team-to-room assignment
        app(EventAttentionService::class)->updateEventAttentionStatus($validated['event']);

        return response()->json(['success' => true]);
    }

    /**
     * Update the sequence of rooms within an event (for drag-and-drop reordering)
     */
    public function updateRoomSequence(Request $request)
    {
        $validated = $request->validate([
            'rooms' => 'required|array',
            'rooms.*.room_id' => 'required|integer|exists:room,id',
            'rooms.*.sequence' => 'required|integer|min:1',
            'event_id' => 'required|integer|exists:event,id',
        ]);

        DB::transaction(function () use ($validated) {
            foreach ($validated['rooms'] as $item) {
                DB::table('room')
                    ->where('id', $item['room_id'])
                    ->where('event', $validated['event_id'])
                    ->update(['sequence' => $item['sequence']]);
            }
        });

        return response()->json(['success' => true]);
    }

    /** A room in the request body must belong to the event the account was checked for. */
    private function roomOfEvent(mixed $eventId): Exists
    {
        return Rule::exists('room', 'id')->where('event', $eventId);
    }

    /**
     * Get the next sequence number for a room in an event
     */
    private function getNextRoomSequence($eventId)
    {
        $maxSequence = DB::table('room')
            ->where('event', $eventId)
            ->max('sequence');
        
        return ($maxSequence ?? 0) + 1;
    }

}