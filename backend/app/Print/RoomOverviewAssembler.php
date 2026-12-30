<?php

declare(strict_types=1);

namespace App\Print;

use App\Export\Rooms\RoomUsageSpreadsheetSource;
use App\Models\Event;
use App\Services\EventTitleService;
use Illuminate\Support\Facades\DB;

/**
 * Room list with times, as in the Excel: which rooms are used for what.
 * The names come from the same source as the Excel "Raumnutzung".
 */
final class RoomOverviewAssembler
{
    public function __construct(private EventTitleService $titles) {}

    /**
     * @return array{title_short: string, title_long: string, days: array<string, list<array{room: string, rows: list<array{time: string, program: string, activity: string}>}>>}
     */
    public function assemble(Event $event): array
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

        return [
            'title_short' => $titles['title_short'],
            'title_long' => $titles['title_long'],
            'days' => (new RoomUsageSpreadsheetSource($event))->overview(),
        ];
    }
}
