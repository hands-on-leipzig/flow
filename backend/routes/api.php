<?php

use App\Http\Controllers\Api\AdminCockpitController;
use App\Http\Controllers\Api\AdminUsageController;
use App\Http\Controllers\Api\AdminHelpController;
use App\Http\Controllers\Api\AfternoonController;
use App\Http\Controllers\Api\CalendarFeedController;
use App\Http\Controllers\Api\CarouselController;
use App\Http\Controllers\Api\CheckInController;
use App\Http\Controllers\Api\CockpitController;
use App\Http\Controllers\Api\ContaoController;
use App\Http\Controllers\Api\DrahtController;
use App\Http\Controllers\Api\EnrollmentsController;
use App\Http\Controllers\Api\EventCockpitController;
use App\Http\Controllers\Api\EventMediaController;
use App\Http\Controllers\Api\EventScreenController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventStaffingAssignmentController;
use App\Http\Controllers\Api\EventStaffingController;
use App\Http\Controllers\Api\EventOrderController;
use App\Http\Controllers\Api\EventTeamDataController;
use App\Http\Controllers\Api\EventTeamFieldController;
use App\Http\Controllers\Api\EventTeamNameController;
use App\Http\Controllers\Api\EventTeamPhotoConsentController;
use App\Http\Controllers\Api\EventTeamPlayersController;
use App\Http\Controllers\Api\EventVolunteerCollectController;
use App\Http\Controllers\Api\EventVolunteerFieldController;
use App\Http\Controllers\Api\EventVolunteerMealOptionController;
use App\Http\Controllers\Api\EventVolunteerRosterController;
use App\Http\Controllers\Api\EventWorkspaceController;
use App\Http\Controllers\Api\ExtraBlockController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\HelpVideoController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\LogoController;
use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\MainTablesController;
use App\Http\Controllers\Api\MatchPlanCatalogController;
use App\Http\Controllers\Api\MParameterController;
use App\Http\Controllers\Api\NewsController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\ParameterController;
use App\Http\Controllers\Api\PlanActivityController;
use App\Http\Controllers\Api\PlanBriefingsController;
use App\Http\Controllers\Api\PlanCeremonyTimesController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PlanExportController;
use App\Http\Controllers\Api\PlanGeneratorController;
use App\Http\Controllers\Api\PlanParameterController;
use App\Http\Controllers\Api\PlanPreviewController;
use App\Http\Controllers\Api\PlanQualityController;
use App\Http\Controllers\Api\PlanRoomTypeController;
use App\Http\Controllers\Api\PowerPointController;
use App\Http\Controllers\Api\PrintGesamtplanController;
use App\Http\Controllers\Api\PrintGotenbergTestController;
use App\Http\Controllers\Api\PrintMatchPlanScoreController;
use App\Http\Controllers\Api\PrintOverviewSheetController;
use App\Http\Controllers\Api\PrintQrSheetController;
use App\Http\Controllers\Api\PrintRoleSheetController;
use App\Http\Controllers\Api\PrintStaffingListController;
use App\Http\Controllers\Api\PrintRoomSheetController;
use App\Http\Controllers\Api\PrintTeamSignController;
use App\Http\Controllers\Api\PrintOrderListController;
use App\Http\Controllers\Api\PrintRoomOverviewController;
use App\Http\Controllers\Api\PrintTeamlisteController;
use App\Http\Controllers\Api\ProgramController;
use App\Http\Controllers\Api\PublicEventLinkController;
use App\Http\Controllers\Api\PublicPlanController;
use App\Http\Controllers\Api\PublicVolunteerInquiryController;
use App\Http\Controllers\Api\PublicVolunteerOpeningsController;
use App\Http\Controllers\Api\PublishController;
use App\Http\Controllers\Api\QualityController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\ScorAdminController;
use App\Http\Controllers\Api\ScorEventAdminController;
use App\Http\Controllers\Api\ScorController;
use App\Http\Controllers\Api\ScorFormAdminController;
use App\Http\Controllers\Api\SeasonPlanBulkController;
use App\Http\Controllers\Api\SharepointController;
use App\Http\Controllers\Api\SlugRegistryController;
use App\Http\Controllers\Api\StatisticController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TeamPlacesController;
use App\Http\Controllers\Api\TeamPublicFormController;
use App\Http\Controllers\Api\UserAccessController;
use App\Http\Controllers\Api\UsageCaptureController;
use App\Http\Controllers\Api\UserRegionalPartnerController;
use App\Http\Controllers\Api\VisibilityController;
use App\Http\Controllers\Api\EventVolunteerInquiryController;
use App\Http\Controllers\Api\VolunteerPersonController;
use App\Http\Controllers\Api\VolunteerPublicFormController;
use App\Models\Event;
use App\Services\SeasonService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => ['pong' => true]);

Route::get('/profile', function (Illuminate\Http\Request $request) {
    return response()->json([
        'user' => $request->get('jwt'),
    ]);
});

// Public routes (no authentication required)
Route::get('/carousel/{event}/slideshows', [CarouselController::class, 'getPublicSlideshowForEvent']);
Route::get('/carousel/{event}/frame', [CarouselController::class, 'getFrame']);
Route::get('/carousel/{event}/wifi', [CarouselController::class, 'getWifi']);
Route::get('/carousel/{event}/screens/{number}', [EventScreenController::class, 'show'])->whereNumber('number');
Route::get('/carousel/{event}/screens/{number}/state', [EventScreenController::class, 'state'])->whereNumber('number');
Route::get('/carousel/{event}/schedule/{window}', [PlanActivityController::class, 'forEvent'])->whereIn('window', ['now', 'next', 'upcoming']); // schedule slides; same options as below
Route::get('/plans/action-now/{planId}', [PlanActivityController::class, 'actionNow'])->middleware('schedule.published:plan,planId'); // optional: ?room=24&point_in_time=YYYY-MM-DD HH:mm
Route::get('/plans/action-next/{planId}', [PlanActivityController::class, 'actionNext'])->middleware('schedule.published:plan,planId'); // optional: ?room=24&interval=15&point_in_time=...
Route::get('/plans/action-upcoming/{planId}', [PlanActivityController::class, 'actionUpcoming'])->middleware('schedule.published:plan,planId'); // now + next; optional: ?room=24&interval=15
Route::get('/plans/{planId}/visitor/roles', [PublicPlanController::class, 'roles'])->middleware('schedule.published:plan,planId,print'); // Public role picker for interactive plan
Route::get('/plans/{planId}/visitor/schedule', [PublicPlanController::class, 'schedule'])->middleware('schedule.published:plan,planId,print'); // Public role-filtered schedule
Route::get('/plans/{planId}/visitor/lane-meetings', [PublicPlanController::class, 'laneMeetings'])->middleware('schedule.published:plan,planId'); // Public first with-team meetings on a jury lane
Route::get('/plans/{planId}/visitor/table-matches', [PublicPlanController::class, 'tableMatches'])->middleware('schedule.published:plan,planId'); // Public matches on a robot-game table
Route::get('/plans/{planId}/visitor/open-volunteer-places', [PublicPlanController::class, 'openVolunteerPlaces'])->middleware('schedule.published:plan,planId'); // Empty robot-game places nobody is named for
Route::get('/events/slug/{slug}', [EventController::class, 'getEventBySlug']); // Public event lookup by slug
Route::get('/events/public/{id}', [EventController::class, 'getPublicEventById']); // Public event lookup by id
Route::get('/events/{event}/team-coordinates', [DrahtController::class, 'getTeamsCoordinates']);
Route::get('/events/{event}/team-lanes', [TeamController::class, 'publicLanes']);
Route::get('/events', [EventController::class, 'index']); // Get list of current events
Route::get('/programs', [ProgramController::class, 'index']); // Catalog from m_first_program
Route::get('/publish/public-information/{eventId}', [PublishController::class, 'scheduleInformation']); // Public publication information
Route::get('/public/volunteer-openings', [PublicVolunteerOpeningsController::class, 'index']); // Hero: events currently seeking helpers
Route::post('/public/volunteer-inquiries', [PublicVolunteerInquiryController::class, 'store'])
    ->middleware('throttle:8,1'); // Hero: ask a regional partner about an open role
Route::get('/public/sharepoint/status', [SharepointController::class, 'status']);
Route::get('/public/sharepoint/documents', [SharepointController::class, 'listDocuments']);
Route::get('/public/sharepoint/documents-file-link', [SharepointController::class, 'getFileLink']);
Route::get('/public/sharepoint/documents-file-stream', [SharepointController::class, 'streamFile']);
Route::get('/public/event-links', [PublicEventLinkController::class, 'index']); // JOIN: public links of a season, addressed with DRAHT ids
Route::get('/plans/public/{eventId}', [PlanController::class, 'getPublicPlanForEvent'])->middleware('schedule.published:event,eventId'); // Public plan lookup by event ID, read only
Route::get('/events/{eventId}/logos', [LogoController::class, 'getEventLogos']); // Public logos for event
// Public geocoding for the maps of FLOW, HERO and JOIN (glass venue map); other websites are turned away.
Route::middleware(['own.apps', 'throttle:60,1'])->group(function () {
    Route::get('/geocode', [EventController::class, 'geocodeAddress']);
    Route::post('/geocode-cities', [EventController::class, 'geocodeCities']);
});
Route::post('/one-link-access', [PublishController::class, 'logOneLinkAccess']); // Public one-link access logging
Route::post('/surface-access', [UsageCaptureController::class, 'surface']);
Route::post('/display-heartbeat', [UsageCaptureController::class, 'heartbeat']);
Route::get('/calendar.ics', [CalendarFeedController::class, 'ics']); // Public ICS subscription (all events in window)
Route::get('/calendar/{key}.ics', [CalendarFeedController::class, 'ics'])
    ->where('key', '[A-Za-z0-9_]+');

// Check-In reception (PIN session; public)
Route::prefix('check-in/{slug}')->group(function () {
    Route::get('/bootstrap', [CheckInController::class, 'bootstrap']);
    Route::post('/session', [CheckInController::class, 'openSession']);
    Route::get('/search', [CheckInController::class, 'search']);
    Route::get('/overview', [CheckInController::class, 'overview']);
    Route::get('/roster', [CheckInController::class, 'roster']);
    Route::get('/organizer', [CheckInController::class, 'organizerContact']);
    Route::get('/wifi', [CheckInController::class, 'wifi']);
    Route::get('/{subjectType}/{subjectId}', [CheckInController::class, 'show'])
        ->where('subjectType', 'team|volunteer');
    Route::get('/{subjectType}/{subjectId}/status', [CheckInController::class, 'status'])
        ->where('subjectType', 'team|volunteer');
    Route::put('/{subjectType}/{subjectId}/status', [CheckInController::class, 'setStatus'])
        ->where('subjectType', 'team|volunteer');
    Route::patch('/{subjectType}/{subjectId}/note', [CheckInController::class, 'updateNote'])
        ->where('subjectType', 'team|volunteer');
});

// Volunteer / team public data entry (OTP session, then lookup + save)
Route::post('/public-volunteer-form/{slug}/otp', [VolunteerPublicFormController::class, 'requestOtp'])
    ->middleware('throttle:8,1');
Route::post('/public-volunteer-form/{slug}/otp/verify', [VolunteerPublicFormController::class, 'verifyOtp'])
    ->middleware('throttle:20,1');
Route::get('/public-volunteer-form/{slug}/lookup', [VolunteerPublicFormController::class, 'lookup']);
Route::get('/public-volunteer-form/{slug}/person/{volunteer}', [VolunteerPublicFormController::class, 'person']);
Route::post('/public-volunteer-form/{slug}/save', [VolunteerPublicFormController::class, 'save']);
Route::get('/public-team-form/for-coach', [TeamPublicFormController::class, 'forCoach']);
Route::post('/public-team-form/{slug}/otp', [TeamPublicFormController::class, 'requestOtp'])
    ->middleware('throttle:8,1');
Route::post('/public-team-form/{slug}/otp/verify', [TeamPublicFormController::class, 'verifyOtp'])
    ->middleware('throttle:20,1');
Route::get('/public-team-form/{slug}/lookup', [TeamPublicFormController::class, 'lookup']);
Route::get('/public-team-form/{slug}/team/{team}', [TeamPublicFormController::class, 'team']);
Route::post('/public-team-form/{slug}/save', [TeamPublicFormController::class, 'save']);

// Cockpit app (PIN session; public)
Route::prefix('cockpit/{slug}')->group(function () {
    Route::get('/bootstrap', [CockpitController::class, 'bootstrap']);
    Route::post('/session', [CockpitController::class, 'openSession']);
    Route::get('/schedule', [CockpitController::class, 'schedule']);
    Route::get('/rounds', [CockpitController::class, 'getRounds']);
    Route::put('/rounds', [CockpitController::class, 'saveRounds']);
    Route::get('/results', [CockpitController::class, 'results']);
    Route::put('/game-round', [CockpitController::class, 'saveGameRound']);
    Route::put('/auto-release', [CockpitController::class, 'saveAutoRelease']);
    Route::get('/organizer', [CockpitController::class, 'organizerContact']);
    Route::get('/wifi', [CockpitController::class, 'wifi']);
    Route::get('/phonebook', [CockpitController::class, 'phonebook']);
    Route::get('/overview', [CockpitController::class, 'overview']);
    Route::get('/attendance-totals', [CockpitController::class, 'attendanceTotals']);
    Route::get('/subjects/{subjectType}/{subjectId}/contacts', [CockpitController::class, 'subjectContacts'])
        ->whereIn('subjectType', ['team', 'volunteer'])->whereNumber('subjectId');
    Route::put('/subjects/{subjectType}/{subjectId}/status', [CockpitController::class, 'setSubjectStatus'])
        ->whereIn('subjectType', ['team', 'volunteer'])->whereNumber('subjectId');
    Route::get('/screens', [CockpitController::class, 'screens']);
    Route::put('/screens/{number}', [CockpitController::class, 'switchScreen'])->whereNumber('number');
    Route::get('/stage-presentations/bootstrap', [CockpitController::class, 'stagePresentationsBootstrap']);
    Route::put('/stage-presentations/selection', [CockpitController::class, 'stagePresentationsSaveSelection']);
    Route::put('/stage-presentations/lock', [CockpitController::class, 'stagePresentationsSetLock']);
    Route::get('/volunteers', [CockpitController::class, 'volunteers']);
    Route::put('/volunteers/public', [CockpitController::class, 'publishVolunteers']);
    Route::put('/volunteers/{match}', [CockpitController::class, 'chooseVolunteer'])->whereNumber('match');
});

Route::prefix('contao')->group(function () {
    Route::get('/test', [ContaoController::class, 'testConnection']);
    Route::get('/score', [ContaoController::class, 'getScore']);
    Route::get('/public/results-links/{eventId}', [ContaoController::class, 'resultLinks'])->whereNumber('eventId');
});

Route::post('/scor/login', [ScorController::class, 'login']);
Route::get('/scor/public/practice/{eventId}', [ScorController::class, 'practice']);
Route::get('/scor/public/results/{eventId}', [ScorController::class, 'published']);
Route::get('/scor/public/game/{eventId}', [ScorController::class, 'game']);
Route::post('/scor/public/practice/score', [ScorController::class, 'practiceScore']);

Route::middleware(['keycloak'])->group(function () {
    // For testing: manually trigger round write
    Route::put('/contao/write-rounds', [ContaoController::class, 'writeRoundsEndpoint'])->middleware('flow.admin');

    Route::get('/environment', function () {
        return response()->json([
            'environment' => app()->environment(),
            'is_dev' => app()->environment('local'),
            'is_test' => app()->environment('staging', 'testing'),
            'is_prod' => app()->environment('production'),
        ]);
    });

    Route::get('/print/{eventId}/role-sheets/catalog', [PrintRoleSheetController::class, 'catalog'])->middleware('event.access:event,eventId');
    Route::get('/print/{eventId}/qr-sheet/logo-layout', [PrintQrSheetController::class, 'logoLayout'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/role-sheets', [PrintRoleSheetController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/staffing-list', [PrintStaffingListController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/room-sheets', [PrintRoomSheetController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/gesamtplan', [PrintGesamtplanController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/teamliste', [PrintTeamlisteController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/room-overview', [PrintRoomOverviewController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/orders-meals', [PrintOrderListController::class, 'meals'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/orders-shirts', [PrintOrderListController::class, 'shirts'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/team-signs', [PrintTeamSignController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/match-plan-score', [PrintMatchPlanScoreController::class, 'download'])->middleware('event.access:event,eventId');
    Route::post('/print/{eventId}/overview-sheet', [PrintOverviewSheetController::class, 'start'])->middleware('event.access:event,eventId');
    Route::get('/print/{eventId}/overview-sheet/{jobId}', [PrintOverviewSheetController::class, 'show'])->middleware('event.access:event,eventId');

    Route::get('/user', fn (Request $r) => $r->input('keycloak_user'));
    Route::get('/user/me', [UserAccessController::class, 'me']);
    Route::get('/user/access', [UserAccessController::class, 'overview']);
    Route::get('/user/access/events/{eventId}/users', [UserAccessController::class, 'eventUsers']);
    Route::post('/user/access/grants', [UserAccessController::class, 'grant']);
    Route::patch('/user/access/grants', [UserAccessController::class, 'update']);
    Route::delete('/user/access/grants', [UserAccessController::class, 'revoke']);
    Route::get('/user/regional-partners', function (Request $request) {
        $user = $request->user();
        if (! $user) {
            return response()->json(['regional_partners' => []]);
        }

        // Use fully qualified column names to avoid ambiguity with pivot table's 'id' column
        // The pivot table 'user_regional_partner' also has an 'id' column, so we need to specify the table
        $regionalPartners = $user->regionalPartners()
            ->select('regional_partner.id', 'regional_partner.name', 'regional_partner.region')
            ->get();

        return response()->json(['regional_partners' => $regionalPartners]);
    });
    Route::get('/user/selected-event', function (Request $request) {
        $user = $request->user();
        $eventId = $user?->selection_event;
        if (! $eventId) {
            return response()->json(['selected_event' => null]);
        }

        $event = Event::find($eventId);
        // Past and future seasons are allowed (view/switch via event modal). Only clear if missing or no access.
        if (! $event || ! $user->hasEventAccess($event->id)) {
            $user->selection_event = null;
            $user->selection_regional_partner = null;
            $user->save();

            return response()->json([
                'selected_event' => null,
                'cleared_stale_season' => true,
            ]);
        }

        return app(EventController::class)->getEvent($eventId);
    });

    Route::delete('/user/selected-event', function (Request $request) {
        $user = $request->user();
        $user->selection_event = null;
        $user->selection_regional_partner = null;
        $user->save();

        return response()->json(['status' => 'ok']);
    });

    Route::post('/user/select-event', function (Request $request) {
        $validated = $request->validate([
            'event' => 'required|integer|exists:event,id',
            'regional_partner' => 'required|integer|exists:regional_partner,id',
        ]);

        $user = $request->user();
        $event = Event::find($validated['event']);

        if (! $event) {
            return response()->json(['error' => 'Event not found'], 404);
        }

        if ((int) $event->regional_partner !== (int) $validated['regional_partner']) {
            return response()->json([
                'error' => 'regional_partner does not match the event',
            ], 422);
        }

        if (! $user->hasEventAccess($event->id)) {
            return response()->json(['error' => 'Forbidden - no access to this event'], 403);
        }

        $user->selection_event = $validated['event'];
        $user->selection_regional_partner = $validated['regional_partner'];
        $user->save();

        return response()->json(['status' => 'ok']);
    });

    // Plan controller (Basis-Funktionen)
    Route::prefix('plans')->group(function () {
        Route::post('/create', [PlanController::class, 'create'])->middleware('flow.admin');
        Route::get('/event/{eventId}', [PlanController::class, 'getOrCreatePlanForEvent'])->middleware('event.access:event,eventId');
        Route::patch('/{id}/lock', [PlanController::class, 'updateLock'])->middleware('event.access:plan,id');
        Route::post('/sync-team-plan/{eventId}', [PlanController::class, 'syncTeamPlanForEvent'])->middleware('event.access:event,eventId');
        Route::delete('/{id}', [PlanController::class, 'delete'])->middleware('event.access:plan,id');
        Route::get('/{planId}/roles', [PlanPreviewController::class, 'planRoles'])->middleware('event.access:plan,planId');
    });

    // Preview controller
    Route::prefix('plans/preview')->group(function () {
        Route::get('/{planId}/overview', [PlanPreviewController::class, 'previewOverview'])->middleware('event.access:plan,planId');
        Route::get('/{planId}/roles-grid', [PlanPreviewController::class, 'previewRolesGrid'])->middleware('event.access:plan,planId');
        Route::get('/{planId}/teams-grid', [PlanPreviewController::class, 'previewTeamsGrid'])->middleware('event.access:plan,planId');
        Route::get('/{planId}/robot-game', [PlanPreviewController::class, 'previewRobotGame'])->middleware('event.access:plan,planId');
        Route::get('/{planId}/activities', [PlanPreviewController::class, 'previewActivities'])->middleware('event.access:plan,planId');
    });

    // PlanActivity controller
    Route::prefix('plans')->group(function () {
        Route::get('/{planId}/room-types', [PlanRoomTypeController::class, 'listRoomTypes'])->middleware('event.access:plan,planId');
    });

    // Generator controller
    Route::prefix('plans')->group(function () {
        Route::post('/{planId}/generate', [PlanGeneratorController::class, 'generate'])->middleware('event.access:plan,planId');
        Route::get('/{planId}/status', [PlanGeneratorController::class, 'status'])->middleware('event.access:plan,planId');
        Route::post('/{planId}/generate-lite', [PlanGeneratorController::class, 'generateLite'])->middleware('event.access:plan,planId');
    });

    // PlanParameter controller
    // Route::get('/plans/{id}/copy-default', [PlanParameterController::class, 'insertParamsFirst']);
    Route::get('/plans/{planId}/ceremony-times', [PlanCeremonyTimesController::class, 'show'])->middleware('event.access:plan,planId');
    Route::get('/plans/{planId}/briefings', [PlanBriefingsController::class, 'show'])->middleware('event.access:plan,planId');
    Route::get('/plans/{id}/parameters', [PlanParameterController::class, 'getParametersForPlan'])->middleware('event.access:plan,id');
    Route::get('/plans/{id}/non-default-parameters', [PlanParameterController::class, 'getNonDefaultParameter'])->middleware('event.access:plan,id');
    Route::post('/plans/{id}/parameters', [PlanParameterController::class, 'updateParameter'])->middleware('event.access:plan,id');

    // ExtraBlock controller
    Route::get('/plans/{id}/extra-blocks', [ExtraBlockController::class, 'getBlocksForPlan'])->middleware('event.access:plan,id');
    Route::post('/plans/{id}/extra-blocks', [ExtraBlockController::class, 'storeOrUpdate'])->middleware('event.access:plan,id');
    Route::delete('/extra-blocks/{id}', [ExtraBlockController::class, 'delete'])->middleware('event.access:extra_block,id');

    Route::get('/plans/{planId}/extra-blocks/slot', [ExtraBlockController::class, 'slotIndex'])->middleware('event.access:plan,planId');
    Route::post('/plans/{planId}/extra-blocks/slot', [ExtraBlockController::class, 'slotStore'])->middleware('event.access:plan,planId');
    Route::get('/plans/{planId}/extra-blocks/slot/{extraBlock}/teams', [ExtraBlockController::class, 'slotTeamAssignments'])->middleware('event.access:plan,planId');
    Route::patch('/plans/{planId}/extra-blocks/slot/{extraBlock}/teams/{programId}/{teamNumberPlan}', [ExtraBlockController::class, 'slotUpdateTeamStart'])->middleware('event.access:plan,planId');
    Route::get('/plans/{planId}/extra-blocks/slot/{extraBlock}/teams/{programId}/{teamNumberPlan}/activities', [ExtraBlockController::class, 'slotTeamActivities'])->middleware('event.access:plan,planId');
    Route::put('/plans/{planId}/extra-blocks/slot/{extraBlock}', [ExtraBlockController::class, 'slotUpdate'])->middleware('event.access:plan,planId');
    Route::delete('/plans/{planId}/extra-blocks/slot/{extraBlock}', [ExtraBlockController::class, 'slotDestroy'])->middleware('event.access:plan,planId');

    // Event controller
    Route::get('/events/selectable', [EventController::class, 'getSelectableEvents']);
    Route::get('/events/{eventId}', [EventController::class, 'getEvent'])->middleware('event.access:event,eventId');
    Route::put('/events/{eventId}', [EventController::class, 'update'])->middleware('event.access:event,eventId');
    Route::post('/events/{eventId}/check-attention', [EventController::class, 'checkAttention'])->middleware('event.access:event,eventId');
    Route::get('/table-names/{eventId}', [EventController::class, 'getTableNames'])->middleware('event.access:event,eventId');
    Route::put('/table-names/{eventId}', [EventController::class, 'updateTableNames'])->middleware('event.access:event,eventId');
    Route::get('/table-field-labels', [EventController::class, 'tableFieldLabels']);

    // Carousel controller
    Route::post('/website-check', [CarouselController::class, 'checkWebsite'])->middleware('throttle:60,1');
    Route::get('/slides/{slide}', [CarouselController::class, 'getSlide']);
    Route::put('/slides/{slide}', [CarouselController::class, 'updateSlide']);
    Route::post('/slides/{slide}/copy', [CarouselController::class, 'copySlide']);
    Route::delete('/slides/{slide}', [CarouselController::class, 'deleteSlide']);
    Route::get('/slideshow/{event}', [CarouselController::class, 'getAllSlideshows']);
    Route::put('/slideshow/{event}/order', [CarouselController::class, 'sortSlideshows']);
    Route::put('/slideshow/{slideshow}/updateOrder', [CarouselController::class, 'updateSlideshowOrder']);
    Route::put('/slideshow/{slideshow}', [CarouselController::class, 'updateSlideshow']);
    Route::delete('/slideshow/{slideshow}', [CarouselController::class, 'deleteSlideshow']);
    Route::put('/slideshow/{slideshow}/add', [CarouselController::class, 'addSlide']);
    Route::post('/slideshow/{event}', [CarouselController::class, 'generateSlideshow']);
    Route::post('/slideshow/{event}/standard', [CarouselController::class, 'ensureStandardSlideshow']);

    // Update public rounds (only authenticated access)
    Route::get('/contao/rounds/{eventId}', [ContaoController::class, 'getRoundsToShowEndpoint'])->middleware('event.access:event,eventId');
    Route::put('/contao/rounds/{eventId}', [ContaoController::class, 'saveRoundsToShow'])->middleware('event.access:event,eventId');

    // Team controller
    Route::post('/events/{event}/teams/sync', [TeamController::class, 'sync'])->middleware('event.access');
    Route::get('/events/{event}/teams/people/export', [TeamController::class, 'exportPeople'])->middleware('event.access');
    Route::get('/events/{event}/teams', [TeamController::class, 'index'])->middleware('event.access');
    Route::put('/events/{event}/teams', [TeamController::class, 'update'])->middleware('event.access');
    Route::post('/events/{event}/teams/update-order', [TeamController::class, 'updateOrder'])->middleware('event.access');
    Route::get('/events/{event}/teams/slot-schedule', [TeamController::class, 'slotSchedule'])->middleware('event.access');
    Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->middleware('event.access:team,team');

    Route::get('/events/{event}/team-fields', [EventTeamFieldController::class, 'index'])->middleware('event.access');
    Route::post('/events/{event}/team-fields', [EventTeamFieldController::class, 'store'])->middleware('event.access');
    Route::put('/events/{event}/team-fields/public-form', [EventTeamFieldController::class, 'replacePublicForm'])->middleware('event.access');
    Route::put('/events/{event}/team-fields/check-in-show', [EventTeamFieldController::class, 'replaceCheckInShow'])->middleware('event.access');
    Route::patch('/events/{event}/team-fields/{field}', [EventTeamFieldController::class, 'update'])->middleware('event.access');
    Route::delete('/events/{event}/team-fields/{field}', [EventTeamFieldController::class, 'destroy'])->middleware('event.access');
    Route::get('/events/{event}/team-data', [EventTeamDataController::class, 'index'])->middleware('event.access');
    Route::put('/events/{event}/team-data-deadline', [EventTeamDataController::class, 'updateDeadline'])->middleware('event.access');
    Route::patch('/events/{event}/teams/{team}/team-data', [EventTeamDataController::class, 'update'])->middleware('event.access');
    Route::get('/events/{event}/teams/{team}/players', [EventTeamPlayersController::class, 'show'])->middleware('event.access');
    Route::put('/events/{event}/teams/{team}/players', [EventTeamPlayersController::class, 'update'])->middleware('event.access');
    Route::put('/events/{event}/teams/{team}/photo-consents', [EventTeamPhotoConsentController::class, 'update'])->middleware('event.access');
    Route::put('/events/{event}/teams/{team}/name', [EventTeamNameController::class, 'update'])->middleware('event.access');
    Route::get('/events/{event}/team-data/export', [EventTeamDataController::class, 'exportXlsx'])->middleware('event.access');

    Route::post('/events/{event}/ensure-workspace', [EventWorkspaceController::class, 'ensure'])->middleware('event.access');

    // Volunteer staffing (pool + roster): personal data, only for accounts of the event or its regional partner
    Route::middleware('volunteer.access')->group(function () {
        Route::put('/volunteers/{volunteer}', [VolunteerPersonController::class, 'update']);
        Route::delete('/volunteers/{volunteer}', [VolunteerPersonController::class, 'destroy']);
    });
    // Ausgabe → Bestellungen: numbers from teams and helpers
    Route::middleware('event.access')->group(function () {
        Route::get('/events/{event}/orders', [EventOrderController::class, 'show']);
        Route::get('/events/{event}/orders/export', [EventOrderController::class, 'exportXlsx']);
    });
    Route::middleware('event.access')->group(function () {
        Route::get('/events/{event}/volunteers', [VolunteerPersonController::class, 'index']);
        Route::post('/events/{event}/volunteers', [VolunteerPersonController::class, 'store']);
        Route::post('/events/{event}/volunteers/import', [VolunteerPersonController::class, 'import']);
        Route::get('/events/{event}/volunteers/export', [VolunteerPersonController::class, 'exportXlsx']);
        Route::get('/events/{event}/volunteer-inquiries', [EventVolunteerInquiryController::class, 'index']);
        Route::post('/events/{event}/volunteer-inquiries/{inquiry}/accept', [EventVolunteerInquiryController::class, 'accept']);
        Route::post('/events/{event}/volunteer-inquiries/{inquiry}/decline', [EventVolunteerInquiryController::class, 'decline']);
        Route::get('/events/{event}/volunteer-fields', [EventVolunteerFieldController::class, 'index']);
        Route::post('/events/{event}/volunteer-fields', [EventVolunteerFieldController::class, 'store']);
        Route::put('/events/{event}/volunteer-fields/public-form', [EventVolunteerFieldController::class, 'replacePublicForm']);
        Route::put('/events/{event}/volunteer-fields/check-in-show', [EventVolunteerFieldController::class, 'replaceCheckInShow']);
        Route::patch('/events/{event}/volunteer-fields/{field}', [EventVolunteerFieldController::class, 'update']);
        Route::delete('/events/{event}/volunteer-fields/{field}', [EventVolunteerFieldController::class, 'destroy']);
        Route::get('/events/{event}/volunteer-meal-options', [EventVolunteerMealOptionController::class, 'index']);
        Route::put('/events/{event}/volunteer-meal-options', [EventVolunteerMealOptionController::class, 'replace']);
        Route::get('/events/{event}/volunteer-collect', [EventVolunteerCollectController::class, 'show']);
        Route::patch('/events/{event}/volunteer-collect', [EventVolunteerCollectController::class, 'update']);
        Route::get('/events/{event}/volunteer-roster', [EventVolunteerRosterController::class, 'index']);
        Route::get('/events/{event}/volunteer-roster/export', [EventVolunteerRosterController::class, 'exportXlsx']);
        Route::post('/events/{event}/volunteer-roster', [EventVolunteerRosterController::class, 'store']);
        Route::patch('/events/{event}/volunteer-roster/{volunteer}/detail', [EventVolunteerRosterController::class, 'updateDetail']);
        Route::patch('/events/{event}/volunteer-roster/{volunteer}/custom', [EventVolunteerRosterController::class, 'updateCustom']);
        Route::put('/events/{event}/volunteer-roster/{volunteer}/cancellation', [EventVolunteerRosterController::class, 'updateCancellation']);
        Route::delete('/events/{event}/volunteer-roster/{volunteer}', [EventVolunteerRosterController::class, 'destroy']);
        Route::get('/events/{event}/staffing', [EventStaffingController::class, 'index']);
        Route::post('/events/{event}/staffing/sync', [EventStaffingController::class, 'sync']);
        Route::post('/events/{event}/staffing/groups/{group}/assignments', [EventStaffingAssignmentController::class, 'store']);
        Route::delete('/events/{event}/staffing/groups/{group}/assignments/{volunteer}', [EventStaffingAssignmentController::class, 'destroy']);
        Route::post('/events/{event}/staffing/roles/{role}/assignments', [EventStaffingAssignmentController::class, 'storeOnRole']);
        Route::delete('/events/{event}/staffing/roles/{role}/assignments/{volunteer}', [EventStaffingAssignmentController::class, 'destroyOnRole']);
        Route::post('/events/{event}/staffing/local-roles', [EventStaffingAssignmentController::class, 'storeLocalRole']);
        Route::put('/events/{event}/staffing/local-roles/{role}', [EventStaffingAssignmentController::class, 'updateLocalRole']);
        Route::delete('/events/{event}/staffing/local-roles/{role}', [EventStaffingAssignmentController::class, 'destroyLocalRole']);
    });

    Route::prefix('logos')->group(function () {
        Route::get('/', [LogoController::class, 'index']);
        Route::post('/', [LogoController::class, 'store']);
        Route::patch('/{logo}', [LogoController::class, 'update']);
        Route::delete('/{logo}', [LogoController::class, 'destroy']);
        Route::post('/{logo}/toggle-event', [LogoController::class, 'toggleEvent']);
        Route::post('/update-sort-order', [LogoController::class, 'updateSortOrder']);
    });

    Route::get('/events/{event}/rooms', [RoomController::class, 'index'])->middleware('event.access');
    Route::get('/events/{event}/rooms/export', [RoomController::class, 'exportXlsx'])->middleware('event.access');
    Route::get('/sharepoint/status', [SharepointController::class, 'status']);
    Route::get('/sharepoint/documents', [SharepointController::class, 'listDocuments']);
    Route::get('/sharepoint/documents-file-link', [SharepointController::class, 'getFileLink']);
    Route::get('/sharepoint/documents-file-stream', [SharepointController::class, 'streamFile']);

    Route::get('/events/{event}/draht-data', [DrahtController::class, 'show'])->middleware('event.access');
    Route::get('/events/{event}/notices', [NoticeController::class, 'index'])->middleware('event.access');
    Route::post('/events/{event}/notices/restore', [NoticeController::class, 'restore'])->middleware('event.access');
    Route::post('/events/{event}/notices/{notice}/hide', [NoticeController::class, 'hide'])->middleware('event.access');
    Route::get('/draht/people/{drahtEventId}', [DrahtController::class, 'getPeople'])->middleware('draht-people.access');
    Route::post('/rooms', [RoomController::class, 'store'])->middleware('event.access:input,event');
    Route::put('/rooms/assign-types', [RoomController::class, 'assignRoomType'])->middleware('event.access:input,event');
    Route::put('/rooms/assign-teams', [RoomController::class, 'assignTeam'])->middleware('event.access:input,event');
    Route::put('/rooms/update-sequence', [RoomController::class, 'updateRoomSequence'])->middleware('event.access:input,event_id');
    Route::put('/rooms/{room}', [RoomController::class, 'update'])->middleware('event.access:room,room');
    Route::delete('/rooms/{room}', [RoomController::class, 'destroy'])->middleware('event.access:room,room');

    Route::get('/room-types/{planId}', [PlanRoomTypeController::class, 'listRoomTypes'])->middleware('event.access:plan,planId');

    Route::prefix('parameter')->group(function () {
        Route::get('/', [ParameterController::class, 'index']);
        Route::get('/condition', [ParameterController::class, 'listConditions']);
        Route::get('/lanes-options', [ParameterController::class, 'listLanesOptions']);
        Route::get('/afternoon-programs', [ParameterController::class, 'afternoonPrograms']);
        Route::post('/condition', [ParameterController::class, 'addCondition'])->middleware(['flow.admin', 'main-tables.writable']);
        Route::put('/condition/{id}', [ParameterController::class, 'updateCondition'])->middleware(['flow.admin', 'main-tables.writable']);
        Route::delete('/condition/{id}', [ParameterController::class, 'deleteCondition'])->middleware(['flow.admin', 'main-tables.writable']);
    });
    Route::get('/plans/{planId}/afternoon/blocks', [AfternoonController::class, 'blocks'])->middleware('event.access:plan,planId');
    Route::put('/plans/{planId}/afternoon/blocks', [AfternoonController::class, 'updateOrder'])->middleware('event.access:plan,planId');
    Route::get('/plans/{planId}/afternoon/own-blocks', [AfternoonController::class, 'ownBlocks'])->middleware('event.access:plan,planId');
    Route::put('/plans/{planId}/afternoon/own-blocks/{code}', [AfternoonController::class, 'updateOwnBlock'])->middleware('event.access:plan,planId');

    Route::prefix('mparams')->group(function () {
        Route::get('/', [MParameterController::class, 'listMparameter']);
        Route::post('/reorder', [MParameterController::class, 'reorderMparameter'])->middleware(['flow.admin', 'main-tables.writable']);  // !!! Reihenfolge in dieser Liste ist wichtig
        Route::post('/{id}', [MParameterController::class, 'updateMparameter'])->middleware(['flow.admin', 'main-tables.writable']);
    });

    Route::get('/admin/scor/events', [ScorAdminController::class, 'events']);
    Route::get('/admin/event-admin', [ScorEventAdminController::class, 'index']);
    Route::post('/admin/event-admin/{eventId}/release', [ScorEventAdminController::class, 'release']);
    Route::post('/admin/event-admin/{eventId}/withdraw', [ScorEventAdminController::class, 'withdraw']);
    Route::post('/admin/event-admin/{eventId}/reset-table', [ScorEventAdminController::class, 'resetTable']);
    Route::post('/admin/event-admin/{eventId}/reset-scores', [ScorEventAdminController::class, 'resetScores']);
    Route::get('/admin/scor/events/{eventId}/helpers', [ScorAdminController::class, 'helpers']);
    Route::post('/admin/scor/events/{eventId}/helpers', [ScorAdminController::class, 'grantHelper']);
    Route::put('/admin/scor/events/{eventId}/local-accounts-mode', [ScorAdminController::class, 'setLocalAccountsMode']);
    Route::get('/admin/scor/log', [ScorAdminController::class, 'log']);
    Route::get('/admin/scor-forms', [ScorFormAdminController::class, 'show']);
    Route::put('/admin/scor-forms/{form}', [ScorFormAdminController::class, 'update']);

    Route::prefix('scor')->group(function () {
        Route::get('/access', [ScorController::class, 'access']);
        Route::get('/events/{eventId}/local-accounts', [ScorController::class, 'localAccounts']);
        Route::post('/events/{eventId}/local-accounts', [ScorController::class, 'createLocalAccount']);
        Route::post('/events/{eventId}/local-accounts/{account}/password', [ScorController::class, 'resetLocalPassword']);
        Route::get('/events', [ScorController::class, 'events']);
        Route::get('/events/{eventId}', [ScorController::class, 'overview']);
        Route::get('/events/{eventId}/results', [ScorController::class, 'results']);
        Route::put('/events/{eventId}/awards', [ScorController::class, 'saveAwards']);
        Route::put('/events/{eventId}/teams/{team}/noteworthy', [ScorController::class, 'tagNoteworthy']);
        Route::put('/events/{eventId}/stage', [ScorController::class, 'pickStage']);
        Route::post('/events/{eventId}/close', [ScorController::class, 'closeEvent']);
        Route::post('/events/{eventId}/release', [ScorController::class, 'releaseEvent']);
        Route::post('/events/{eventId}/mock-data', [ScorController::class, 'mockData']);
        Route::post('/events/{eventId}/reopen', [ScorController::class, 'reopenEvent']);
        Route::post('/events/{eventId}/coach-mail', [ScorController::class, 'sendResults']);
        Route::get('/events/{eventId}/jury-pdfs', [ScorController::class, 'juryPdfs']);
        Route::get('/events/{eventId}/rounds/{round}/teams/{team}', [ScorController::class, 'referee']);
        Route::put('/events/{eventId}/rounds/{round}/teams/{team}', [ScorController::class, 'saveReferee']);
        Route::post('/events/{eventId}/rounds/{round}/teams/{team}/confirm', [ScorController::class, 'confirmReferee']);
        Route::post('/events/{eventId}/rounds/{round}/teams/{team}/reopen', [ScorController::class, 'reopenReferee']);
        Route::get('/events/{eventId}/teams/{team}/jury', [ScorController::class, 'jury']);
        Route::put('/events/{eventId}/teams/{team}/jury', [ScorController::class, 'saveJury']);
        Route::post('/events/{eventId}/teams/{team}/jury/complete', [ScorController::class, 'completeJury']);
        Route::post('/events/{eventId}/teams/{team}/jury/reopen', [ScorController::class, 'reopenJury']);
    });

    Route::prefix('admin/user-regional-partners')->group(function () {
        Route::get('/', [UserRegionalPartnerController::class, 'index']);
        Route::get('/statistics', [UserRegionalPartnerController::class, 'statistics']);
        Route::get('/selection-data', [UserRegionalPartnerController::class, 'getSelectionData']);
        Route::post('/', [UserRegionalPartnerController::class, 'store']);
        Route::delete('/', [UserRegionalPartnerController::class, 'destroy']);
    });

    Route::prefix('admin/plan-quality')->group(function () {
        Route::get('/events', [PlanQualityController::class, 'listEvents']);
        Route::get('/events.xlsx', [PlanQualityController::class, 'spreadsheet']);
        Route::post('/evaluate/{planId}', [PlanQualityController::class, 'evaluatePlan']);
    });

    Route::get('/admin/cockpit.xlsx', [AdminCockpitController::class, 'spreadsheet']);
    Route::get('/admin/cockpit', [AdminCockpitController::class, 'index']);
    Route::get('/admin/cockpit/events/{event}/team-dot', [AdminCockpitController::class, 'teamDot']);
    Route::get('/admin/cockpit/events/{event}/contact-emails', [AdminCockpitController::class, 'contactEmails']);
    Route::get('/admin/cockpit/events/{event}/slideshow', [AdminCockpitController::class, 'slideshow']);
    Route::get('/admin/cockpit/events/{event}/prints', [AdminCockpitController::class, 'prints']);
    Route::get('/admin/usage.xlsx', [AdminUsageController::class, 'spreadsheet']);
    Route::get('/admin/usage', [AdminUsageController::class, 'index']);

    Route::get('/admin/enrollments', [EnrollmentsController::class, 'index']);

    Route::prefix('admin/main-tables')->group(function () {
        Route::get('/', [MainTablesController::class, 'index']);
        Route::get('/export', [MainTablesController::class, 'export'])->middleware('main-tables.writable');
        Route::post('/create-pr', [MainTablesController::class, 'createPR'])->middleware('main-tables.writable');
        Route::get('/{table}/schema', [MainTablesController::class, 'schema']);
        Route::get('/{table}/count', [MainTablesController::class, 'getCount']);
        Route::get('/{table}/columns', [MainTablesController::class, 'getTableColumns']);
        Route::get('/{table}', [MainTablesController::class, 'getTableData']);
        Route::post('/{table}', [MainTablesController::class, 'store'])->middleware('main-tables.writable');
        Route::put('/{table}/{id}', [MainTablesController::class, 'update'])->middleware('main-tables.writable');
        Route::delete('/{table}/{id}', [MainTablesController::class, 'destroy'])->middleware('main-tables.writable');
    });

    Route::prefix('admin/match-plans')->group(function () {
        Route::get('/programs', [MatchPlanCatalogController::class, 'programs']);
        Route::get('/supported', [MatchPlanCatalogController::class, 'supported']);
        Route::get('/', [MatchPlanCatalogController::class, 'show']);
        Route::put('/', [MatchPlanCatalogController::class, 'save'])->middleware('main-tables.writable');
        Route::delete('/', [MatchPlanCatalogController::class, 'destroy'])->middleware('main-tables.writable');
        Route::post('/quality', [MatchPlanCatalogController::class, 'quality']);
        Route::post('/propose', [MatchPlanCatalogController::class, 'propose']);
    });

    Route::get('/seasons', function () {
        $seasons = DB::table('m_season')
            ->select('id', 'name', 'year')
            ->orderBy('year', 'desc')
            ->get()
            ->toArray(); // Convert Collection to array

        return response()->json($seasons);
    });
    Route::get('/current-season', function () {
        $id = SeasonService::currentSeasonId();

        return response()->json([
            'id' => $id,
            'year' => DB::table('m_season')->where('id', $id)->value('year'),
        ]);
    });

    Route::get('/draht/events/{eventId}', [DrahtController::class, 'show'])->middleware('event.access:event,eventId');
    Route::get('/admin/draht/sync-draht-regions', [DrahtController::class, 'getAllRegions']);
    Route::get('/admin/draht/sync-draht-events/{seasonId}', [DrahtController::class, 'getAllEventsAndTeams']);

    Route::get('/calendar-feeds', [CalendarFeedController::class, 'feeds']); // Kalender zum Abonnieren
    Route::post('/calendar-feeds/{key}/link', [CalendarFeedController::class, 'subscribe'])
        ->where('key', '[A-Za-z0-9_]+')->middleware('throttle:30,1');
    Route::get('/admin/calendar', [CalendarFeedController::class, 'overview'])->middleware('flow.admin');

    Route::get('/admin/slugs', [SlugRegistryController::class, 'index']); // Übersicht der Slugs und öffentlichen Links einer Saison

    Route::prefix('publish')->group(function () {
        Route::get('/link/{eventId}', [PublishController::class, 'linkAndQRcode'])->middleware('event.access:event,eventId');      // Link und QR-Code holen, ggfs. generieren
        Route::post('/regenerate/{eventId}', [PublishController::class, 'regenerateLinkAndQRcode'])->middleware('flow.admin'); // Link und QR-Code neu generieren (Admin)
        Route::put('/slug/{eventId}', [PublishController::class, 'setSlug'])->middleware('event.access:event,eventId');            // Slug von Hand setzen, Link und QR-Code neu bauen
        Route::post('/regenerate-season/{seasonId}', [PublishController::class, 'regenerateLinksForSeason'])->middleware('flow.admin'); // Links für alle Events einer Saison regenerieren (Admin)
        Route::post('/information/{eventId}', [PublishController::class, 'scheduleInformation'])->middleware('event.access:event,eventId'); // Infos nach Aussen
        Route::get('/level/{eventId}', [PublishController::class, 'getPublicationLevel'])->middleware('event.access:event,eventId');
        Route::post('/level/{eventId}', [PublishController::class, 'setPublicationLevel'])->middleware('event.access:event,eventId');
        Route::post('/preview-level/{eventId}', [PublishController::class, 'setPublicationPreviewLevel'])->middleware('event.access:event,eventId');
        Route::get('/helper-search/{eventId}', [PublishController::class, 'getPublicHelperSearch'])->middleware('event.access:event,eventId');
        Route::post('/helper-search/{eventId}', [PublishController::class, 'setPublicHelperSearch'])->middleware('event.access:event,eventId');
        Route::get('/volunteer-data-entry/{eventId}', [PublishController::class, 'getPublicVolunteerDataEntry'])->middleware('event.access:event,eventId');
        Route::post('/volunteer-data-entry/{eventId}', [PublishController::class, 'setPublicVolunteerDataEntry'])->middleware('event.access:event,eventId');
        Route::get('/team-data-entry/{eventId}', [PublishController::class, 'getPublicTeamDataEntry'])->middleware('event.access:event,eventId');
        Route::post('/team-data-entry/{eventId}', [PublishController::class, 'setPublicTeamDataEntry'])->middleware('event.access:event,eventId');
        Route::get('/pdf_download/{type}/{eventId}', [PublishController::class, 'download'])->middleware('event.access:event,eventId');
        Route::get('/pdf_preview/{type}/{eventId}', [PublishController::class, 'preview'])->middleware('event.access:event,eventId');
    });

    Route::prefix('events/{event}/check-in')->middleware('event.access')->group(function () {
        Route::get('/settings', [CheckInController::class, 'getSettings']);
        Route::put('/settings', [CheckInController::class, 'updateSettings']);
        Route::post('/reset', [CheckInController::class, 'reset']);
    });

    Route::prefix('events/{event}/screens')->middleware('event.access')->group(function () {
        Route::get('/', [EventScreenController::class, 'index']);
        Route::post('/', [EventScreenController::class, 'store']);
        Route::put('/order', [EventScreenController::class, 'sort']);
        Route::put('/{number}', [EventScreenController::class, 'update'])->whereNumber('number');
        Route::delete('/{number}', [EventScreenController::class, 'destroy'])->whereNumber('number');
    });

    Route::prefix('events/{event}/media')->middleware('event.access')->group(function () {
        Route::get('/', [EventMediaController::class, 'index']);
        Route::post('/', [EventMediaController::class, 'store']);
        Route::delete('/{media}', [EventMediaController::class, 'destroy'])->whereNumber('media');
    });

    Route::prefix('events/{event}/cockpit')->middleware('event.access')->group(function () {
        Route::get('/schedule', [EventCockpitController::class, 'schedule']);
        Route::get('/timeshift/bootstrap', [EventCockpitController::class, 'timeshiftBootstrap']);
        Route::post('/timeshift/shift', [EventCockpitController::class, 'timeshiftShift']);
        Route::get('/results', [EventCockpitController::class, 'results']);
        Route::put('/game-round', [EventCockpitController::class, 'saveGameRound']);
        Route::put('/auto-release', [EventCockpitController::class, 'saveAutoRelease']);
        Route::post('/app-test-clock', [EventCockpitController::class, 'appTestClock']);
        Route::get('/rounds', [EventCockpitController::class, 'getRounds']);
        Route::put('/rounds', [EventCockpitController::class, 'saveRounds']);
        Route::get('/stage-presentations/bootstrap', [EventCockpitController::class, 'stagePresentationsBootstrap']);
        Route::put('/stage-presentations/selection', [EventCockpitController::class, 'stagePresentationsSaveSelection']);
        Route::put('/stage-presentations/lock', [EventCockpitController::class, 'stagePresentationsSetLock']);
        Route::get('/volunteers', [EventCockpitController::class, 'volunteers']);
        Route::put('/volunteers/public', [EventCockpitController::class, 'publishVolunteers']);
        Route::put('/volunteers/{match}', [EventCockpitController::class, 'chooseVolunteer'])->whereNumber('match');
        Route::get('/attendance-totals', [EventCockpitController::class, 'attendanceTotals']);
        Route::get('/overview', [EventCockpitController::class, 'overview']);
        Route::get('/phonebook', [EventCockpitController::class, 'phonebook']);
        Route::get('/subjects/{subjectType}/{subjectId}/contacts', [EventCockpitController::class, 'subjectContacts'])
            ->whereIn('subjectType', ['team', 'volunteer'])->whereNumber('subjectId');
        Route::put('/subjects/{subjectType}/{subjectId}/status', [EventCockpitController::class, 'setSubjectStatus'])
            ->whereIn('subjectType', ['team', 'volunteer'])->whereNumber('subjectId');
        Route::get('/settings', [CockpitController::class, 'getSettings']);
        Route::put('/settings', [CockpitController::class, 'updateSettings']);
        Route::post('/reset', [CockpitController::class, 'reset']);
    });

    Route::prefix('export')->group(function () {
        Route::get('/ready/{eventId}', [PlanExportController::class, 'dataReadiness'])->middleware('event.access:event,eventId');
        Route::get('/match-teams/{planId}/{round}', [PlanExportController::class, 'matchTeams'])->middleware('event.access:plan,planId');
        Route::match(['get', 'post'], '/name-tags/{eventId}', [LabelController::class, 'nameTagsPdf'])
            ->middleware('event.access:event,eventId');
    });

    // PowerPoint (FLOW-1627); storing and deleting templates is for admins only
    Route::get('/events/{eventId}/powerpoint/placeholders', [PowerPointController::class, 'placeholders'])->middleware('event.access:event,eventId');
    Route::post('/events/{eventId}/powerpoint/fill', [PowerPointController::class, 'fill'])->middleware('event.access:event,eventId');
    Route::get('/powerpoint/templates', [PowerPointController::class, 'templates']);
    Route::post('/powerpoint/templates', [PowerPointController::class, 'storeTemplate']);
    Route::get('/powerpoint/templates/{name}', [PowerPointController::class, 'downloadTemplate']);
    Route::delete('/powerpoint/templates/{name}', [PowerPointController::class, 'deleteTemplate']);
    Route::post('/events/{eventId}/powerpoint/templates/{name}/fill', [PowerPointController::class, 'fillTemplate'])->middleware('event.access:event,eventId');

    // Quality controller
    Route::prefix('quality')->group(function () {
        Route::post('/qrun', [QualityController::class, 'startQRun'])->middleware('flow.admin');                   // Start eines neuen Runs
        Route::get('/qruns', [QualityController::class, 'listQRuns'])->middleware('flow.admin');                    // Alle Runs auflisten
        Route::get('/qplans/{qRunId}', [QualityController::class, 'listQPlans'])->middleware('flow.admin');          // Alle Pläne zu einem Run
        Route::get('/details/{qPlanId}', [QualityController::class, 'getQPlanDetails'])->middleware('flow.admin');  // Einzelplan-Details (by QPlan ID)
        Route::get('/details-by-plan/{planId}', [QualityController::class, 'getQPlanDetailsByPlan'])->middleware('event.access:plan,planId'); // Details mit Auto-Generierung (by Plan ID)
        Route::post('/rerun', [QualityController::class, 'rerunQPlans'])->middleware('flow.admin');
        Route::delete('/delete/{qRunId}', [QualityController::class, 'deleteQRun'])->middleware('flow.admin');        // Löschen eines Runs und aller zugehörigen Pläne
        Route::delete('/preview-runs', [QualityController::class, 'deletePreviewQRuns'])->middleware('flow.admin'); // Preview/ReRun (selection null), ohne Event-Pläne
        // compress endpoint removed (no longer needed)
    });

    // Statistic controller (Cockpit drill-down modals)
    Route::prefix('stats')->group(function () {
        Route::get('/one-link-access/{eventId}', [StatisticController::class, 'oneLinkAccessChart'])->middleware('flow.admin');
        Route::get('/timeline/{planId}', [StatisticController::class, 'timeline'])->middleware('flow.admin');
        Route::get('/extra-blocks/{planId}', [StatisticController::class, 'getExtraBlocksDetails'])->middleware('flow.admin');
    });

    // Visibility controller
    Route::prefix('visibility')->group(function () {
        Route::get('/roles', [VisibilityController::class, 'getRoles']);
        Route::get('/activity-types', [VisibilityController::class, 'getActivityTypes']);
        Route::get('/activity-type-categories', [VisibilityController::class, 'getActivityTypeCategories']);
        Route::get('/matrix', [VisibilityController::class, 'getMatrix']);
        Route::post('/toggle', [VisibilityController::class, 'toggleVisibility'])->middleware(['flow.admin', 'main-tables.writable']);
        Route::post('/bulk-toggle', [VisibilityController::class, 'bulkToggle'])->middleware(['flow.admin', 'main-tables.writable']);
        Route::post('/roles/reorder', [VisibilityController::class, 'reorderRoles'])->middleware(['flow.admin', 'main-tables.writable']);
    });

    // News controller
    Route::prefix('news')->group(function () {
        Route::get('/unread', [NewsController::class, 'getUnreadNews']);
        Route::post('/{id}/mark-read', [NewsController::class, 'markAsRead']);
    });

    Route::prefix('help')->group(function () {
        Route::get('/catalog', [HelpController::class, 'catalog']);
        Route::get('/screens/{key}', [HelpController::class, 'show']);
        Route::post('/actions/{id}/open', [HelpController::class, 'open']);
        Route::post('/actions/{id}/feedback', [HelpController::class, 'feedback']);
        Route::get('/videos', [HelpVideoController::class, 'index']);
    });

    Route::prefix('admin/help')->group(function () {
        Route::post('/videos', [HelpVideoController::class, 'store']);
        Route::post('/videos/reorder', [HelpVideoController::class, 'reorder']);
        Route::put('/videos/{id}', [HelpVideoController::class, 'update'])->whereNumber('id');
        Route::delete('/videos/{id}', [HelpVideoController::class, 'destroy'])->whereNumber('id');
        Route::post('/videos/{id}/image', [HelpVideoController::class, 'uploadImage'])->whereNumber('id');

        Route::get('/topics', [AdminHelpController::class, 'topics']);
        Route::post('/topics', [AdminHelpController::class, 'storeTopic'])->middleware('main-tables.writable');
        Route::post('/topics/reorder', [AdminHelpController::class, 'reorderTopics'])->middleware('main-tables.writable');
        Route::put('/topics/{id}', [AdminHelpController::class, 'updateTopic'])->middleware('main-tables.writable');
        Route::delete('/topics/{id}', [AdminHelpController::class, 'destroyTopic'])->middleware('main-tables.writable');

        Route::get('/screens', [AdminHelpController::class, 'screens']);
        Route::put('/screens/{id}', [AdminHelpController::class, 'updateScreen'])->middleware('main-tables.writable');
        Route::post('/screens/{screenId}/actions', [AdminHelpController::class, 'assignAction'])->middleware('main-tables.writable');
        Route::delete('/screens/{screenId}/actions/{actionId}', [AdminHelpController::class, 'unassignAction'])->middleware('main-tables.writable');

        Route::get('/actions', [AdminHelpController::class, 'actions']);
        Route::post('/actions', [AdminHelpController::class, 'storeAction'])->middleware('main-tables.writable');
        Route::put('/actions/{id}', [AdminHelpController::class, 'updateAction'])->middleware('main-tables.writable');
        Route::delete('/actions/{id}', [AdminHelpController::class, 'destroyAction'])->middleware('main-tables.writable');
        Route::post('/actions/reorder', fn () => abort(405));
        Route::post('/actions/{id}/steps', fn () => abort(405));
        Route::post('/actions/{id}/steps/reorder', fn () => abort(405));
        Route::put('/steps/{id}', fn () => abort(405));
        Route::delete('/steps/{id}', fn () => abort(405));
    });

    // Admin news routes (protected by api/admin path check in middleware)
    Route::prefix('admin/news')->group(function () {
        Route::get('/', [NewsController::class, 'index']);
        Route::post('/', [NewsController::class, 'store']);
        Route::delete('/{id}', [NewsController::class, 'destroy']);
        Route::get('/{id}/stats', [NewsController::class, 'stats']);
    });

    // Admin external API routes (applications and API keys)
    Route::prefix('admin/applications')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\ApplicationController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\ApplicationController::class, 'store']);
        Route::get('/{id}', [\App\Http\Controllers\Api\ApplicationController::class, 'show']);
        Route::put('/{id}', [\App\Http\Controllers\Api\ApplicationController::class, 'update']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\ApplicationController::class, 'destroy']);

        // API key management
        Route::post('/{applicationId}/api-keys', [\App\Http\Controllers\Api\ApplicationController::class, 'createApiKey']);
        Route::put('/{applicationId}/api-keys/{apiKeyId}', [\App\Http\Controllers\Api\ApplicationController::class, 'updateApiKey']);
        Route::delete('/{applicationId}/api-keys/{apiKeyId}', [\App\Http\Controllers\Api\ApplicationController::class, 'deleteApiKey']);
    });

    // Admin helper functions routes
    Route::prefix('admin/helpers')->group(function () {
        Route::post('/gotenberg-test', [PrintGotenbergTestController::class, 'download']);
        Route::post('/logos/cleanup-orphaned', [LogoController::class, 'cleanupOrphanedLogos']); // Admin: Clean up orphaned logos
        Route::get('/team-places', [TeamPlacesController::class, 'show']);
        Route::post('/team-places', [TeamPlacesController::class, 'search']); // Searches some missing towns, asked again until none is missing
        Route::prefix('season-plans')->group(function () {
            Route::get('/', [SeasonPlanBulkController::class, 'summary']);
            Route::post('/empty', [SeasonPlanBulkController::class, 'empty']);
            Route::post('/regenerate', [SeasonPlanBulkController::class, 'regenerate']);
        });
    });

    Route::prefix('admin/sharepoint')->group(function () {
        Route::get('/', [SharepointController::class, 'getAdminConfig']);
        Route::put('/', [SharepointController::class, 'updateAdminConfig']);
        Route::post('/test', [SharepointController::class, 'testConnection']);
    });

    Route::prefix('admin/mail')->group(function () {
        Route::get('/', [MailController::class, 'status']);
        Route::get('/notifications', [MailController::class, 'notifications']);
        Route::get('/notifications/{key}/preview', [MailController::class, 'preview'])
            ->where('key', '[A-Za-z0-9._-]+');
        Route::post('/test', [MailController::class, 'sendTest']);
    });
});
