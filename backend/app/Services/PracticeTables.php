<?php

namespace App\Services;

use App\Enums\FirstProgram;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Practice tables (Challenge) and practice mats (Future 8+): in a room all day, never an activity.
 * An expert parameter says how many there are; each has its own room type and needs a room.
 */
class PracticeTables
{
    /** @var array<int, array{parameter: string, code: string, label: string}> */
    private const KINDS = [
        FirstProgram::CHALLENGE->value => [
            'parameter' => 'c_practice_tables',
            'code' => 'c_practice_table_',
            'label' => 'Übungstische',
        ],
        FirstProgram::FUTURE_8->value => [
            'parameter' => 'f8_practice_mats',
            'code' => 'f8_practice_mat_',
            'label' => 'Übungsmatten',
        ],
    ];

    /**
     * One item per table or mat, in the shape RoomTypeFetcherService uses.
     *
     * @return Collection<int, object>
     */
    public function items(int $planId): Collection
    {
        $codes = $this->codes($planId);
        if ($codes === []) {
            return collect();
        }

        return DB::table('m_room_type as rt')
            ->leftJoin('m_room_type_group as rg', 'rt.room_type_group', '=', 'rg.id')
            ->whereIn('rt.code', $codes)
            ->orderBy('rt.sequence')
            ->get([
                'rg.id as group_id',
                'rg.name as group_name',
                'rg.sequence as group_seq',
                'rt.id as type_id',
                'rt.name as type_name',
                'rt.sequence as type_seq',
                'rt.first_program',
                DB::raw("'room_type' as item_type"),
            ]);
    }

    /**
     * Where they are, not how many: each room once per program. Room null = at least one has no room yet.
     *
     * @return array<int, array{label: string, rooms: list<object|null>}> program id => label and rooms by name
     */
    public function roomsByProgram(int $planId): array
    {
        $codes = $this->codes($planId);
        if ($codes === []) {
            return [];
        }

        $eventId = DB::table('plan')->where('id', $planId)->value('event');
        $rows = DB::table('m_room_type as rt')
            ->leftJoin('room_type_room as rtr', fn ($join) => $join->on('rtr.room_type', '=', 'rt.id')
                ->where('rtr.event', $eventId))
            ->leftJoin('room', 'room.id', '=', 'rtr.room')
            ->whereIn('rt.code', $codes)
            ->orderBy('room.name')
            ->get([
                'rt.first_program',
                'room.id',
                'room.name',
                'room.navigation_instruction as navigation',
                'room.is_accessible as accessible',
            ]);

        $result = [];
        foreach (self::KINDS as $programId => $kind) {
            $rooms = $rows->where('first_program', $programId)->unique('id');
            if ($rooms->isNotEmpty()) {
                $result[$programId] = [
                    'label' => $kind['label'],
                    'rooms' => $rooms->map(fn (object $room) => $room->id === null ? null : $room)->values()->all(),
                ];
            }
        }

        return $result;
    }

    /**
     * Codes of the room types in use: attached programs only, numbered up to the parameter.
     * Reads the values directly, because PlanParameter::load() also writes.
     *
     * @return list<string>
     */
    private function codes(int $planId): array
    {
        $counts = DB::table('m_parameter as mp')
            ->join('event_program as ep', 'ep.first_program', '=', 'mp.first_program')
            ->join('plan', 'plan.event', '=', 'ep.event')
            ->leftJoin('plan_param_value as ppv', fn ($join) => $join->on('ppv.parameter', '=', 'mp.id')
                ->on('ppv.plan', '=', 'plan.id'))
            ->where('plan.id', $planId)
            ->whereIn('mp.name', array_column(self::KINDS, 'parameter'))
            ->get(['mp.name', 'mp.value', 'ppv.set_value'])
            ->mapWithKeys(fn (object $row) => [$row->name => (int) ($row->set_value ?? $row->value)]);

        $codes = [];
        foreach (self::KINDS as $kind) {
            for ($number = 1; $number <= ($counts[$kind['parameter']] ?? 0); $number++) {
                $codes[] = $kind['code'].$number;
            }
        }

        return $codes;
    }
}
