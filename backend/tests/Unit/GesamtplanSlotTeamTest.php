<?php

namespace Tests\Unit;

use App\Print\GesamtplanAssembler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class GesamtplanSlotTeamTest extends TestCase
{
    public static function slots(): array
    {
        return [
            'team of its program' => ['c_slot_block', 3, 2, 'Alpha'],
            'number only known in another program' => ['c_slot_block', 3, 5, ''],
            'no program, one team has the number' => ['g_slot_block', null, 5, 'Gamma'],
            'no program, two teams have the number' => ['g_slot_block', null, 2, ''],
        ];
    }

    #[DataProvider('slots')]
    public function test_slot_names_only_a_certain_team(string $code, ?int $program, int $number, string $name): void
    {
        $teams = [
            2 => [2 => (object) ['name' => 'Beta'], 5 => (object) ['name' => 'Gamma']],
            3 => [2 => (object) ['name' => 'Alpha']],
        ];
        $class = new ReflectionClass(GesamtplanAssembler::class);

        $row = $class->getMethod('withSlotTeam')->invoke($class->newInstanceWithoutConstructor(), (object) [
            'activity_type_code' => $code, 'activity_first_program_id' => $program, 'slot_team' => $number,
        ], $teams);

        $this->assertSame($name, $row->slot_team_name);
    }
}
