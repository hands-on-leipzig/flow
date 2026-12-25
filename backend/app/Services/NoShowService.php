<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Plan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One no-show for team list, Check-In and Cockpit.
 *
 * team_plan.noshow is what schedule, print and stage selection read, so every no-show of a team ends up there.
 * A check_in record exists in addition when the no-show was set on the day (Check-In or Cockpit);
 * that is how a Check-In reset knows which ones to take back. Volunteers only have the check_in record.
 */
class NoShowService
{
    /**
     * Check-In records of the event as they count, keyed "subject_type:subject_id".
     * Teams marked in the team list appear as no-show; those entries are not for saving.
     *
     * @return Collection<string, CheckIn>
     */
    public function records(Event $event): Collection
    {
        $records = CheckIn::query()
            ->where('event', $event->id)
            ->get()
            ->keyBy(fn (CheckIn $row) => $row->subject_type.':'.$row->subject_id);

        foreach ($this->markedTeamIds($event) as $teamId) {
            $key = CheckIn::SUBJECT_TEAM.':'.$teamId;
            if ($records->get($key)?->isNoShow()) {
                continue;
            }
            $records->put($key, new CheckIn([
                'event' => $event->id,
                'subject_type' => CheckIn::SUBJECT_TEAM,
                'subject_id' => $teamId,
                'status' => CheckIn::STATUS_NO_SHOW,
                'reception_note' => $records->get($key)?->reception_note,
            ]));
        }

        return $records;
    }

    /** From the team list: no check_in record, so a Check-In reset leaves it alone. */
    public function setInTeamList(Event $event, int $teamId, bool $noShow): void
    {
        if (! $noShow) {
            $this->lift($event, CheckIn::SUBJECT_TEAM, $teamId);

            return;
        }

        $this->markTeams($event, [$teamId], true);
    }

    /** From Check-In or Cockpit. */
    public function setOnTheDay(CheckIn $record, Event $event, ?string $reason, ?string $source, ?string $note): void
    {
        $record->status = CheckIn::STATUS_NO_SHOW;
        $record->checked_in_at = null;
        $record->no_show_reason = $reason;
        $record->no_show_source = $source;
        $record->reception_note = $note === '' ? null : $note;

        DB::transaction(function () use ($record, $event) {
            $record->save();
            if ($record->subject_type === CheckIn::SUBJECT_TEAM) {
                $this->markTeams($event, [(int) $record->subject_id], true);
            }
        });
    }

    public function lift(Event $event, string $subjectType, int $subjectId): void
    {
        DB::transaction(function () use ($event, $subjectType, $subjectId) {
            CheckIn::query()
                ->where('event', $event->id)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->where('status', CheckIn::STATUS_NO_SHOW)
                ->delete();
            if ($subjectType === CheckIn::SUBJECT_TEAM) {
                $this->markTeams($event, [$subjectId], false);
            }
        });
    }

    /** Drops all Check-In records and the no-shows set with them; no-shows from the team list stay. */
    public function reset(Event $event): int
    {
        return DB::transaction(function () use ($event) {
            $teamIds = CheckIn::query()
                ->where('event', $event->id)
                ->where('subject_type', CheckIn::SUBJECT_TEAM)
                ->where('status', CheckIn::STATUS_NO_SHOW)
                ->pluck('subject_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->markTeams($event, $teamIds, false);

            return CheckIn::query()->where('event', $event->id)->delete();
        });
    }

    /** @return list<int> */
    private function markedTeamIds(Event $event): array
    {
        $planId = $this->planId($event);
        if (! $planId) {
            return [];
        }

        return DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->where('team.event', $event->id)
            ->where('team_plan.plan', $planId)
            ->where('team_plan.noshow', true)
            ->pluck('team.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @param list<int> $teamIds */
    private function markTeams(Event $event, array $teamIds, bool $noShow): void
    {
        $planId = $this->planId($event);
        if ($planId && $teamIds !== []) {
            DB::table('team_plan')->where('plan', $planId)->whereIn('team', $teamIds)->update(['noshow' => $noShow]);
        }
    }

    private function planId(Event $event): ?int
    {
        $id = Plan::query()->where('event', $event->id)->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }
}
