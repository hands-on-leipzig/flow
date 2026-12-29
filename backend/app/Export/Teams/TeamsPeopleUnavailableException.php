<?php

namespace App\Export\Teams;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * DRAHT did not deliver the people of at least one program, so the list would have gaps.
 * The failed call itself is already logged by DrahtController.
 */
final class TeamsPeopleUnavailableException extends RuntimeException implements ShouldntReport
{
    /**
     * @param  list<string>  $programLabels
     */
    public function __construct(array $programLabels)
    {
        parent::__construct(
            'Die Daten aus der Anmeldung für '.implode(', ', $programLabels)
            .' sind gerade nicht verfügbar. Versuche es später noch einmal.'
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage()], 503);
    }
}
