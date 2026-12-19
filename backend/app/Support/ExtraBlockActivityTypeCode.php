<?php

namespace App\Support;

use App\Enums\FirstProgram;

/**
 * Maps extra_block.first_program to m_activity_type_detail.code for free, slot and afternoon blocks.
 */
final class ExtraBlockActivityTypeCode
{
    /** Row of the planner's own block in the Nachmittag list, whatever program the block has. */
    public const AFTERNOON_PLACEHOLDER = 'g_afternoon_block';

    /** @return list<string> */
    public static function allFreeCodes(): array
    {
        return [
            'c_free_block',
            'e_free_block',
            'g_free_block',
            'f8_free_block',
        ];
    }

    /** @return list<string> */
    public static function allSlotCodes(): array
    {
        return [
            'c_slot_block',
            'e_slot_block',
            'g_slot_block',
            'f8_slot_block',
        ];
    }

    public static function forFree(int $firstProgram): string
    {
        return match ($firstProgram) {
            FirstProgram::CHALLENGE->value => 'c_free_block',
            FirstProgram::EXPLORE->value => 'e_free_block',
            FirstProgram::FUTURE_8->value => 'f8_free_block',
            FirstProgram::JOINT->value => 'g_free_block',
            default => 'g_free_block',
        };
    }

    /** Not a free code: lite generation deletes and rewrites those without rebuilding the stage. */
    public static function forAfternoon(int $firstProgram): string
    {
        return match ($firstProgram) {
            FirstProgram::CHALLENGE->value => 'c_afternoon_block',
            FirstProgram::FUTURE_8->value => 'f8_afternoon_block',
            default => self::AFTERNOON_PLACEHOLDER,
        };
    }

    public static function forSlot(int $firstProgram): string
    {
        return match ($firstProgram) {
            FirstProgram::CHALLENGE->value => 'c_slot_block',
            FirstProgram::EXPLORE->value => 'e_slot_block',
            FirstProgram::FUTURE_8->value => 'f8_slot_block',
            FirstProgram::JOINT->value => 'g_slot_block',
            default => 'g_slot_block',
        };
    }
}
