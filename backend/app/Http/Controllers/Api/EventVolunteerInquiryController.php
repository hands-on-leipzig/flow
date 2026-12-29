<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\VolunteerInquiry;
use App\Services\VolunteerInquiryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventVolunteerInquiryController extends Controller
{
    public function __construct(
        private VolunteerInquiryService $inquiries,
    ) {}

    public function index(Event $event): JsonResponse
    {
        return response()->json([
            'inquiries' => $this->inquiries->pendingForEvent($event),
        ]);
    }

    public function accept(Request $request, Event $event, VolunteerInquiry $inquiry): JsonResponse
    {
        $choice = $request->validate([
            'person_id' => 'nullable|integer',
            'create_new' => 'sometimes|boolean',
        ]);

        return response()->json([
            'inquiry' => $this->inquiries->accept(
                $event,
                $inquiry,
                isset($choice['person_id']) ? (int) $choice['person_id'] : null,
                (bool) ($choice['create_new'] ?? false),
            ),
        ]);
    }

    public function decline(Event $event, VolunteerInquiry $inquiry): JsonResponse
    {
        return response()->json([
            'inquiry' => $this->inquiries->decline($event, $inquiry),
        ]);
    }
}
