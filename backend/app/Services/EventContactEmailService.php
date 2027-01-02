<?php

namespace App\Services;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use Illuminate\Support\Facades\Log;

/** E-mail addresses of the contacts DRAHT names for an event. Read live, FLOW does not store them. */
class EventContactEmailService
{
    public function __construct(
        private readonly DrahtController $draht,
    ) {}

    /**
     * Each program is a DRAHT event of its own and can name other contacts.
     *
     * @return array{emails: list<string>, answered: bool} answered is false if DRAHT failed for a program
     */
    public function forEvent(Event $event): array
    {
        $emails = [];
        $answered = true;

        foreach ($event->programs()->whereNotNull('draht_id')->pluck('draht_id')->filter()->unique() as $drahtId) {
            try {
                $response = $this->draht->makeDrahtCall("/handson/events/{$drahtId}/scheduledata");
                $payload = $response->ok() ? $response->json() : null;
            } catch (\Throwable $e) {
                Log::warning('DRAHT contacts failed', ['event_id' => $event->id, 'error' => $e->getMessage()]);
                $payload = null;
            }
            if (! is_array($payload)) {
                $answered = false;

                continue;
            }
            foreach ($this->contacts($payload['contact'] ?? null) as $contact) {
                $email = is_array($contact) && is_string($contact['contact_email'] ?? null) ? trim($contact['contact_email']) : '';
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emails[strtolower($email)] ??= $email;
                }
            }
        }

        return ['emails' => array_values($emails), 'answered' => $answered];
    }

    /** @return array<int|string, mixed> DRAHT sends a list or the same list serialized by PHP */
    private function contacts(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = @unserialize($raw, ['allowed_classes' => false]);
        }

        return is_array($raw) ? $raw : [];
    }
}
