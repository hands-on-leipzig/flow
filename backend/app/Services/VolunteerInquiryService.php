<?php

namespace App\Services;

use App\Mail\VolunteerInquiryAcceptedMail;
use App\Mail\VolunteerInquiryDeclinedMail;
use App\Mail\VolunteerInquiryPlannerMail;
use App\Models\Event;
use App\Models\EventVolunteerRoster;
use App\Models\User;
use App\Models\VolunteerInquiry;
use App\Models\VolunteerPerson;
use App\Support\GermanMobileNumber;
use App\Support\PublicHelperSearchPayload;
use App\Support\VolunteerPersonMatcher;
use Carbon\Carbon;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class VolunteerInquiryService
{
    public function __construct(
        private EventTitleService $eventTitles,
        private VolunteerCancellationService $cancellations,
    ) {}

    /**
     * @param  array{event_id: int, role: string, first_name: string, last_name: string, email: string, mobile?: string|null, message?: string|null, draht_id?: int|null}  $input
     * @return array{inquiry_id: int}
     */
    public function submit(array $input): array
    {
        $event = Event::query()->with('regionalPartner')->find((int) ($input['event_id'] ?? 0));
        if (! $event) {
            throw ValidationException::withMessages([
                'event_id' => 'Veranstaltung nicht gefunden.',
            ]);
        }

        $this->assertEventAcceptsInquiries($event);

        $role = trim((string) ($input['role'] ?? ''));
        if ($role === '' || ! $this->roleIsOpen($event, $role)) {
            throw ValidationException::withMessages([
                'role' => 'Diese Rolle wird gerade nicht gesucht.',
            ]);
        }

        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $firstName = trim((string) ($input['first_name'] ?? ''));
        $lastName = trim((string) ($input['last_name'] ?? ''));
        $message = $this->nullableTrim($input['message'] ?? null);

        $mobileResult = GermanMobileNumber::validateAndNormalize($input['mobile'] ?? null, $event->country);
        if (! $mobileResult['ok']) {
            throw ValidationException::withMessages([
                'mobile' => $mobileResult['error'],
            ]);
        }

        $drahtId = $this->positiveInt($input['draht_id'] ?? null);

        $inquiry = DB::transaction(function () use ($event, $role, $email, $firstName, $lastName, $message, $mobileResult, $drahtId) {
            $existing = VolunteerInquiry::query()
                ->where('event', $event->id)
                ->where('email', $email)
                ->where('role', $role)
                ->where('status', VolunteerInquiry::STATUS_PENDING)
                ->first();

            $payload = [
                'event' => $event->id,
                'volunteer_person' => null,
                'draht_id' => $drahtId,
                'role' => $role,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'mobile' => $mobileResult['normalized'],
                'message' => $message,
                'status' => VolunteerInquiry::STATUS_PENDING,
                'decided_at' => null,
            ];

            if ($existing) {
                $existing->fill($payload);
                $existing->save();

                return $existing;
            }

            $payload['created_at'] = now();

            return VolunteerInquiry::create($payload);
        });

        if ($inquiry->wasRecentlyCreated) {
            $this->notifyPlanners($event, $inquiry);
        }

        return ['inquiry_id' => (int) $inquiry->id];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pendingForEvent(Event $event): array
    {
        $inquiries = VolunteerInquiry::query()
            ->where('event', $event->id)
            ->where('status', VolunteerInquiry::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        if ($inquiries->isEmpty()) {
            return [];
        }

        $rp = (int) $event->regional_partner;
        $matcher = VolunteerPersonMatcher::forPartner($rp);

        return $inquiries->map(function (VolunteerInquiry $inquiry) use ($rp, $matcher) {
            $known = $inquiry->hasAccount() && $this->personWithSameAccount($rp, (int) $inquiry->draht_id);

            return [
                ...$this->serialize($inquiry),
                'matches' => $known ? [] : array_map(fn (VolunteerPerson $person) => [
                    'id' => $person->id,
                    'first_name' => $person->first_name,
                    'last_name' => $person->last_name,
                    'email' => $person->email,
                    'mobile' => $person->mobile,
                    'organization' => $person->organization,
                ], $this->matchingPeople($inquiry, $matcher)),
            ];
        })->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function accept(
        Event $event,
        VolunteerInquiry $inquiry,
        ?int $personId = null,
        bool $createNew = false,
    ): array
    {
        $this->assertInquiryOnEvent($event, $inquiry);
        $this->assertPending($inquiry);

        $inquiry = DB::transaction(function () use ($event, $inquiry, $personId, $createNew) {
            $person = $this->resolveOrCreatePerson($event, $inquiry, $personId, $createNew);

            EventVolunteerRoster::firstOrCreate(
                [
                    'event' => $event->id,
                    'volunteer_person' => $person->id,
                ],
                [
                    'created_at' => now(),
                ]
            );
            // Offering help again takes back an earlier cancellation.
            $this->cancellations->withdraw((int) $event->id, (int) $person->id);

            $inquiry->volunteer_person = $person->id;
            $inquiry->status = VolunteerInquiry::STATUS_ACCEPTED;
            $inquiry->decided_at = now();
            $inquiry->save();

            return $inquiry->fresh();
        });

        $this->notifyInquirer(
            $inquiry,
            new VolunteerInquiryAcceptedMail(
                eventName: $this->eventName($event),
                personName: $this->personName($inquiry),
            ),
        );

        return $this->serialize($inquiry);
    }

    /**
     * @return array<string, mixed>
     */
    public function decline(Event $event, VolunteerInquiry $inquiry): array
    {
        $this->assertInquiryOnEvent($event, $inquiry);
        $this->assertPending($inquiry);

        $inquiry->status = VolunteerInquiry::STATUS_DECLINED;
        $inquiry->decided_at = now();
        $inquiry->save();

        $this->notifyInquirer(
            $inquiry,
            new VolunteerInquiryDeclinedMail(
                eventName: $this->eventName($event),
            ),
        );

        return $this->serialize($inquiry);
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(VolunteerInquiry $inquiry): array
    {
        return [
            'id' => (int) $inquiry->id,
            'event' => (int) $inquiry->event,
            'role' => $inquiry->role,
            'first_name' => $inquiry->first_name,
            'last_name' => $inquiry->last_name,
            'email' => $inquiry->email,
            'mobile' => $inquiry->mobile,
            'message' => $inquiry->message,
            'draht_id' => $inquiry->hasAccount() ? (int) $inquiry->draht_id : null,
            'has_account' => $inquiry->hasAccount(),
            'status' => $inquiry->status,
            'created_at' => optional($inquiry->created_at)?->toIso8601String(),
        ];
    }

    private function resolveOrCreatePerson(
        Event $event,
        VolunteerInquiry $inquiry,
        ?int $personId,
        bool $createNew,
    ): VolunteerPerson {
        $rp = (int) $event->regional_partner;
        $drahtId = $inquiry->hasAccount() ? (int) $inquiry->draht_id : null;

        $person = $this->personWithSameAccount($rp, $drahtId);

        if (! $person && ! $createNew) {
            $matches = $this->matchingPeople($inquiry, VolunteerPersonMatcher::forPartner($rp));
            $person = collect($matches)->firstWhere('id', $personId);
            if (! $person && ($matches !== [] || $personId !== null)) {
                throw ValidationException::withMessages([
                    'person_id' => 'Unter Personen hat sich etwas geändert. Bitte neu laden und noch einmal auswählen.',
                ]);
            }
        }

        if ($person) {
            // Only fill gaps, never replace what the planners stored.
            $person->draht_id = $person->draht_id ?: $drahtId;
            $person->email = $person->email ?: $inquiry->email;
            $person->mobile = $person->mobile ?: $inquiry->mobile;
            $person->save();

            return $person;
        }

        return VolunteerPerson::create([
            'regional_partner' => $rp,
            'draht_id' => $drahtId,
            'first_name' => $inquiry->first_name,
            'last_name' => $inquiry->last_name,
            'email' => $inquiry->email,
            'mobile' => $inquiry->mobile,
        ]);
    }

    private function personWithSameAccount(int $regionalPartner, ?int $drahtId): ?VolunteerPerson
    {
        if (! $drahtId) {
            return null;
        }

        return VolunteerPerson::query()
            ->where('regional_partner', $regionalPartner)
            ->where('draht_id', $drahtId)
            ->first();
    }

    /**
     * People who could be the inquirer. Two different accounts are two different people.
     *
     * @param  VolunteerPersonMatcher<VolunteerPerson>  $matcher
     * @return list<VolunteerPerson>
     */
    private function matchingPeople(VolunteerInquiry $inquiry, VolunteerPersonMatcher $matcher): array
    {
        return array_values(array_filter(
            $matcher->find($inquiry->first_name, $inquiry->last_name, $inquiry->email),
            fn (VolunteerPerson $person) => ! $inquiry->hasAccount() || ! $person->hasAccount(),
        ));
    }

    private function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    private function assertInquiryOnEvent(Event $event, VolunteerInquiry $inquiry): void
    {
        if ((int) $inquiry->event !== (int) $event->id) {
            abort(404);
        }
    }

    private function assertPending(VolunteerInquiry $inquiry): void
    {
        if (! $inquiry->isPending()) {
            throw ValidationException::withMessages([
                'inquiry' => 'Diese Anfrage ist bereits entschieden.',
            ]);
        }
    }

    private function assertEventAcceptsInquiries(Event $event): void
    {
        if (! (bool) $event->public_helper_search) {
            throw ValidationException::withMessages([
                'event_id' => 'Für diese Veranstaltung ist keine Helfer:innen-Suche veröffentlicht.',
            ]);
        }

        $seasonId = SeasonService::currentSeasonId();
        if ((int) $event->season !== (int) $seasonId) {
            throw ValidationException::withMessages([
                'event_id' => 'Veranstaltung nicht gefunden.',
            ]);
        }

        if (! $event->date) {
            throw ValidationException::withMessages([
                'event_id' => 'Veranstaltung nicht gefunden.',
            ]);
        }

        $start = Carbon::parse($event->date)->startOfDay();
        $days = max((int) ($event->days ?: 1), 1);
        $end = $start->copy()->addDays($days - 1)->endOfDay();
        if ($end->lt(Carbon::today())) {
            throw ValidationException::withMessages([
                'event_id' => 'Diese Veranstaltung liegt in der Vergangenheit.',
            ]);
        }
    }

    private function roleIsOpen(Event $event, string $role): bool
    {
        $payload = PublicHelperSearchPayload::forEvent($event);
        foreach ($payload['scopes'] ?? [] as $scope) {
            foreach ($scope['roles'] ?? [] as $openRole) {
                if (strcasecmp((string) $openRole, $role) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function notifyPlanners(Event $event, VolunteerInquiry $inquiry): void
    {
        $emails = $this->plannerEmails($event);
        if ($emails === []) {
            return;
        }

        $this->sendMailSafely($emails, new VolunteerInquiryPlannerMail(
            eventName: $this->eventName($event),
            personName: $this->personName($inquiry),
            role: (string) $inquiry->role,
        ));
    }

    private function notifyInquirer(VolunteerInquiry $inquiry, Mailable $mail): void
    {
        $this->sendMailSafely((string) $inquiry->email, $mail);
    }

    /**
     * @return list<string>
     */
    private function plannerEmails(Event $event): array
    {
        $rpId = (int) $event->regional_partner;
        if ($rpId <= 0) {
            return [];
        }

        $userIds = DB::table('user_regional_partner')
            ->where('regional_partner', $rpId)
            ->where('source', \App\Support\FlowAccess::SOURCE_DRAHT)
            ->where('can_flow', true)
            ->pluck('user');

        $eventUserIds = DB::table('event_user_access')
            ->where('event', $event->id)
            ->where('can_flow', true)
            ->pluck('user');

        $userIds = $userIds->merge($eventUserIds)->unique()->values();

        if ($userIds->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $userIds)
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter(fn ($email) => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  string|list<string>  $to
     */
    private function sendMailSafely(string|array $to, Mailable $mail): void
    {
        $recipients = array_values(array_filter(
            array_map(
                fn ($email) => strtolower(trim((string) $email)),
                is_array($to) ? $to : [$to],
            ),
            fn ($email) => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        ));

        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send($mail);
        } catch (\Throwable $e) {
            Log::error('Volunteer inquiry mail failed', [
                'mailable' => $mail::class,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function eventName(Event $event): string
    {
        $name = trim($this->eventTitles->getEventTitleLong($event));

        return $name !== '' ? $name : 'Veranstaltung';
    }

    private function personName(VolunteerInquiry $inquiry): string
    {
        return trim($inquiry->first_name.' '.$inquiry->last_name);
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
