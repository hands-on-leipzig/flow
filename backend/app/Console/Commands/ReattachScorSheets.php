<?php

namespace App\Console\Commands;

use App\Scor\ScorSheetReattach;
use Illuminate\Console\Command;

class ReattachScorSheets extends Command
{
    protected $signature = 'scor:reattach-sheets {event : FLOW event id} {--apply : write the shown rounds; without it nothing changes}';

    protected $description = 'Give SCORE referee sheets whose match was replaced by a plan regeneration their round again';

    public function handle(ScorSheetReattach $reattach): int
    {
        $rows = $reattach->plan((int) $this->argument('event'));
        if ($rows === []) {
            $this->info('Keine Schiri-Bögen ohne Runde.');

            return self::SUCCESS;
        }

        $this->table(
            ['Bogen', 'Team', 'Name', 'alter Match', 'Punkte', 'Runde', 'neuer Match', 'Weg'],
            array_map(fn (array $row) => [
                $row['sheet'],
                $row['team_number'] ?? $row['team'],
                $row['team_name'],
                $row['old_match'],
                $row['points'],
                $row['round'] ?? '–',
                $row['match'] ?? '–',
                $row['method'],
            ], $rows),
        );

        if (!$this->option('apply')) {
            $this->comment('Nur Vorschau. Mit --apply schreiben.');

            return self::SUCCESS;
        }

        $this->info('Zugeordnet: '.$reattach->apply($rows).' von '.count($rows));

        return self::SUCCESS;
    }
}
