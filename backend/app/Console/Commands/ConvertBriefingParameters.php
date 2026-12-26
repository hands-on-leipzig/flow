<?php

namespace App\Console\Commands;

use App\Services\BriefingParameterConversion;
use Illuminate\Console\Command;

class ConvertBriefingParameters extends Command
{
    protected $signature = 'briefings:convert-parameters';

    protected $description = 'Carry changed briefing settings of existing plans over to the signed distance parameters';

    public function handle(BriefingParameterConversion $conversion): int
    {
        $this->info("Briefing values converted: {$conversion->convert()}");

        return self::SUCCESS;
    }
}
