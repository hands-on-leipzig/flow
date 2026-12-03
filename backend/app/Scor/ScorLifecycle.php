<?php

namespace App\Scor;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\DrahtController;
use App\Mail\ScorJuryResultMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Close, release, coach mail, and the playground window before the event day.
 */
final class ScorLifecycle
{
    /**
     * @return array{closed: bool, released: bool, playground: bool, playground_publishes: bool, mail_body: string}
     */
    public function state(int $eventId): array
    {
        $row = $this->row($eventId);

        return [
            'closed' => $row?->closed_at !== null,
            'released' => $row?->released_at !== null,
            'playground' => $this->playground($eventId),
            'playground_publishes' => ScorMockData::available(),
            'mail_body' => (string) ($row->mail_body ?? $this->defaultMail()),
        ];
    }

    public function close(User $user, int $eventId): array
    {
        $this->assertEventAdmin($user, $eventId);
        $this->touch($eventId, ['closed_at' => now()]);

        return $this->state($eventId);
    }

    public function release(User $user, int $eventId): array
    {
        if (!$user->isFlowAdmin()) {
            throw new ScorAccessException('Veröffentlichen kann nur ein FLOW-Admin.');
        }
        if (!$this->state($eventId)['closed']) {
            throw new ScorAccessException('Zuerst bestätigt der Veranstalter die Ergebnisse als final.', 422);
        }
        if ($this->playgroundLocks($eventId)) {
            throw new ScorAccessException('Während der Spielwiese wird nichts veröffentlicht.', 422);
        }
        $this->touch($eventId, ['released_at' => now()]);

        return $this->state($eventId);
    }

    public function reopen(User $user, int $eventId): array
    {
        $this->assertEventAdmin($user, $eventId);
        if ($this->state($eventId)['released'] && !$user->isFlowAdmin()) {
            throw new ScorAccessException('Nach der Veröffentlichung nimmt nur ein FLOW-Admin die Auswertung zurück.', 422);
        }
        $this->touch($eventId, ['closed_at' => null, 'released_at' => null]);

        return $this->state($eventId);
    }

    /**
     * Take the public page down. The final confirmation stays.
     */
    public function withdrawRelease(User $user, int $eventId): array
    {
        $this->assertFlowAdmin($user);
        $this->assertEvent($eventId);
        $this->touch($eventId, ['released_at' => null]);

        return $this->state($eventId);
    }

    /**
     * Clear trophies and nominations and open the table again. Sheets stay.
     */
    public function resetTable(User $user, int $eventId): array
    {
        $this->assertFlowAdmin($user);
        $this->assertEvent($eventId);
        if (Schema::hasTable('scor_award')) {
            DB::table('scor_award')->where('event', $eventId)->delete();
        }
        $this->touch($eventId, ['closed_at' => null, 'released_at' => null]);

        return $this->state($eventId);
    }

    /**
     * Wipe every SCORE sheet, award and stage pick for one event.
     */
    public function resetEvaluations(User $user, int $eventId): array
    {
        $this->assertFlowAdmin($user);
        $this->assertEvent($eventId);
        $this->wipeScores($eventId);
        $this->touch($eventId, [
            'closed_at' => null,
            'released_at' => null,
            'playground_reset_at' => null,
        ]);

        return $this->state($eventId);
    }

    public function saveMail(User $user, int $eventId, string $body): array
    {
        $this->assertEventAdmin($user, $eventId);
        $this->touch($eventId, ['mail_body' => trim($body)]);

        return $this->state($eventId);
    }

    public function assertWritable(int $eventId): void
    {
        if ($this->state($eventId)['closed']) {
            throw new ScorAccessException('Die Auswertung ist geschlossen.', 423);
        }
    }

    public function assertPublic(int $eventId): void
    {
        if ($this->playgroundLocks($eventId) || !$this->state($eventId)['released']) {
            throw new ScorAccessException('Die Ergebnisse sind nicht veröffentlicht.', 404);
        }
    }

    /**
     * @return array{sent: int, missing: list<string>}
     */
    public function sendCoachMail(User $user, int $eventId): array
    {
        $this->assertEventAdmin($user, $eventId);
        $state = $this->state($eventId);
        if (!$state['released']) {
            throw new ScorAccessException('Die Mail geht erst nach der Veröffentlichung.', 422);
        }

        $sent = 0;
        $missing = [];
        $eventName = $this->eventName($eventId);
        $live = ScorMailRoute::production();
        foreach ($this->juryTeams($eventId) as $team) {
            $emails = $this->coachEmails($eventId, (int) $team->id);
            $deliverTo = ScorMailRoute::recipients($emails);
            if ($deliverTo === []) {
                $missing[] = trim($team->team_number_hot.' '.$team->name);
                continue;
            }
            $pdf = $this->juryPdf($eventId, $team, $eventName);
            $message = Mail::to($deliverTo);
            if ($live && is_string($user->email) && $user->email !== '') {
                $message->cc($user->email);
            }
            $message->send(new ScorJuryResultMail(
                $eventName,
                (string) $team->name,
                $state['mail_body'],
                $pdf,
            ));
            $sent++;
        }

        return ['sent' => $sent, 'missing' => $missing];
    }

    /**
     * The same filled jury PDFs the coaches get by mail, one per team, in one ZIP.
     * Open before and after the release.
     *
     * @return array{filename: string, content: string}
     */
    public function juryArchive(User $user, int $eventId): array
    {
        $this->assertEventAdmin($user, $eventId);
        $teams = $this->juryTeams($eventId);
        if ($teams === []) {
            throw new ScorAccessException('Diese Veranstaltung hat keine Future-Teams.', 422);
        }
        $eventName = $this->eventName($eventId);

        $path = tempnam(sys_get_temp_dir(), 'scor-jury-');
        if ($path === false) {
            throw new ScorAccessException('Das ZIP konnte nicht angelegt werden.', 500);
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new ScorAccessException('Das ZIP konnte nicht angelegt werden.', 500);
            }
            $used = [];
            foreach ($teams as $team) {
                $name = $this->fileName('Jurybewertung '.$team->team_number_hot.' '.$team->name);
                $file = $name.'.pdf';
                for ($i = 2; isset($used[$file]); $i++) {
                    $file = $name.'_'.$i.'.pdf';
                }
                $used[$file] = true;
                $zip->addFromString($file, $this->juryPdf($eventId, $team, $eventName));
            }
            $zip->close();
            $content = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }

        return [
            'filename' => $this->fileName('Jurybewertungen '.$eventName).'.zip',
            'content' => $content,
        ];
    }

    /**
     * Wipe practice sheets the day before the event.
     */
    public function resetPlaygroundDue(): int
    {
        if (!Schema::hasTable('event')) {
            return 0;
        }
        $tomorrow = now('Europe/Berlin')->addDay()->toDateString();
        $events = DB::table('event')->whereDate('date', $tomorrow)->pluck('id');
        $count = 0;
        foreach ($events as $eventId) {
            $row = $this->row((int) $eventId);
            if ($row?->playground_reset_at) {
                continue;
            }
            $this->wipeScores((int) $eventId);
            $this->touch((int) $eventId, ['playground_reset_at' => now(), 'closed_at' => null, 'released_at' => null]);
            $count++;
        }

        return $count;
    }

    public function playground(int $eventId): bool
    {
        $date = DB::table('event')->where('id', $eventId)->value('date');
        if (!$date) {
            return false;
        }

        return now()->startOfDay()->lt(\Carbon\Carbon::parse($date)->startOfDay());
    }

    /**
     * Dev and Test publish during the playground so the whole flow can be tried.
     */
    private function playgroundLocks(int $eventId): bool
    {
        return $this->playground($eventId) && !ScorMockData::available();
    }

    private function wipeScores(int $eventId): void
    {
        foreach (['scor_sheet', 'scor_noteworthy', 'scor_stage_pick', 'scor_award'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('event', $eventId)->delete();
            }
        }
    }

    private function assertFlowAdmin(User $user): void
    {
        if (!$user->isFlowAdmin()) {
            throw new ScorAccessException('Das geht nur als FLOW-Admin.');
        }
    }

    private function assertEvent(int $eventId): void
    {
        if (!DB::table('event')->where('id', $eventId)->exists()) {
            throw new ScorAccessException('Veranstaltung nicht gefunden.', 404);
        }
    }

    private function assertEventAdmin(User $user, int $eventId): void
    {
        if ($user->isFlowAdmin()) {
            return;
        }
        $admin = DB::table('event_user_access')
            ->where('user', $user->id)
            ->where('event', $eventId)
            ->where('can_scor_admin', true)
            ->exists();
        if (!$admin) {
            throw new ScorAccessException('Das geht nur mit dem Recht Veranstaltung-Admin.');
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function touch(int $eventId, array $values): void
    {
        if (!Schema::hasTable('scor_event')) {
            throw new ScorAccessException('Der Veranstaltungsstatus ist noch nicht eingerichtet.', 503);
        }
        if (DB::table('scor_event')->where('event', $eventId)->exists()) {
            DB::table('scor_event')->where('event', $eventId)->update($values);

            return;
        }
        DB::table('scor_event')->insert(array_merge(['event' => $eventId], $values));
    }

    private function row(int $eventId): ?object
    {
        if (!Schema::hasTable('scor_event')) {
            return null;
        }

        return DB::table('scor_event')->where('event', $eventId)->first();
    }

    /**
     * @return list<object>
     */
    private function juryTeams(int $eventId): array
    {
        return DB::table('team')
            ->where('event', $eventId)
            ->where('first_program', FirstProgram::FUTURE_8->value)
            ->orderBy('team_number_hot')
            ->get()
            ->all();
    }

    private function juryPdf(int $eventId, object $team, string $eventName): string
    {
        try {
            return app(JuryResultPdf::class)->forTeam($eventId, $team, $eventName);
        } catch (\RuntimeException $e) {
            throw new ScorAccessException($e->getMessage(), 503);
        }
    }

    private function eventName(int $eventId): string
    {
        return (string) (DB::table('event')->where('id', $eventId)->value('name') ?? 'Veranstaltung');
    }

    private function fileName(string $text): string
    {
        $text = strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $text = (string) preg_replace('/\s+/', '_', trim($text));
        $text = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $text);

        return trim($text, '_-') !== '' ? $text : 'Jurybewertung';
    }

    /**
     * @return list<string>
     */
    private function coachEmails(int $eventId, int $teamId): array
    {
        $team = DB::table('team')->where('id', $teamId)->first();
        $hot = trim((string) ($team->team_number_hot ?? ''));
        $program = DB::table('event_program')->where('event', $eventId)->whereNotNull('draht_id')->first();
        if (!$team || $hot === '' || !$program) {
            return [];
        }
        try {
            $payload = app(DrahtController::class)->getPeople((int) $program->draht_id)->getData(true);
        } catch (\Throwable) {
            return [];
        }
        $teamData = is_array($payload) ? ($payload[$hot] ?? $payload[(int) $hot] ?? null) : null;
        if (!is_array($teamData)) {
            return [];
        }
        $emails = [];
        foreach ($teamData['coaches'] ?? [] as $coach) {
            $email = trim((string) (is_array($coach) ? ($coach['email'] ?? '') : ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }

    private function defaultMail(): string
    {
        return 'Anbei die Jurybewertung eures Teams. Die Ergebnisse sind veröffentlicht.';
    }
}
