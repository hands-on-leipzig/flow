<?php

declare(strict_types=1);

namespace App\Print;

use App\Models\Event;
use App\Models\EventVolunteerRoster;
use App\Services\EventTitleService;
use App\Support\EventOrderSummary;
use App\Support\VolunteerRosterDetailFields;
use Illuminate\Support\Facades\DB;

/**
 * Lists for ordering: dishes with their total, and helpers with their T-shirt.
 * The meal numbers come from {@see EventOrderSummary}, so print, screen and Excel agree.
 */
final class OrderListAssembler
{
    public function __construct(private EventTitleService $titles) {}

    /**
     * @return array{title_short: string, title_long: string, rows: list<array{label: string, count: int}>}
     */
    public function meals(Event $event): array
    {
        $meals = EventOrderSummary::forEvent($event)['meals'];
        $rows = [];
        foreach ($meals['rows'] as $row) {
            $rows[] = ['label' => (string) $row['label'], 'count' => (int) $row['teams'] + (int) $row['helpers']];
        }

        return $this->document($event, $rows);
    }

    /**
     * Helpers who did not call off, by last name. Without cut and size the text is a question mark.
     *
     * @return array{title_short: string, title_long: string, rows: list<array{label: string, count: int}>}
     */
    public function shirts(Event $event): array
    {
        $roster = EventVolunteerRoster::query()
            ->where('event', $event->id)
            ->whereNull('cancelled_at')
            ->with(['person', 'detail'])
            ->get()
            ->filter(fn (EventVolunteerRoster $row) => $row->person !== null);

        $rows = [];
        foreach ($roster as $row) {
            $cut = (string) ($row->detail?->t_shirt_cut ?? '');
            $size = (string) ($row->detail?->t_shirt_size ?? '');
            $rows[] = [
                'last' => trim((string) $row->person->last_name),
                'first' => trim((string) $row->person->first_name),
                'text' => $cut !== '' && $size !== ''
                    ? trim(VolunteerRosterDetailFields::exportLabel($cut).' '.$size)
                    : '?',
            ];
        }
        usort($rows, fn (array $a, array $b) => strcoll(mb_strtolower($a['last'].' '.$a['first']), mb_strtolower($b['last'].' '.$b['first'])));

        return $this->document($event, array_map(
            fn (array $row) => ['label' => trim($row['first'].' '.$row['last']), 'text' => $row['text']],
            $rows,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{title_short: string, title_long: string, rows: list<array<string, mixed>>}
     */
    private function document(Event $event, array $rows): array
    {
        $programs = DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $event->id)
            ->orderBy('fp.sequence')
            ->pluck('fp.name')
            ->map(fn ($name) => (object) ['name' => $name])
            ->all();
        $titles = $this->titles->titles((object) [
            'name' => $event->name ?? '',
            'level' => $event->level ?? 0,
            'programs' => $programs,
        ]);

        return ['title_short' => $titles['title_short'], 'title_long' => $titles['title_long'], 'rows' => $rows];
    }
}
