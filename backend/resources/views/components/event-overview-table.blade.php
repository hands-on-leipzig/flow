@php
// Calculate global time range for all days
$globalEarliestHour = null;
$globalLatestHour = null;

// First pass: calculate global time range
foreach($eventsByDay as $dayKey => $dayData) {
    $allEvents = collect($dayData['events']);
    $earliestStart = $allEvents->min('earliest_start');
    $latestEnd = $allEvents->max('latest_end');
    
    // Find earliest and latest hours for this day
    $dayEarliestHour = $earliestStart->hour;
    $dayLatestHour = $latestEnd->hour;
    if ($latestEnd->minute > 0) $dayLatestHour++; // Round up if there are minutes
    
    // Update global min/max hours
    if ($globalEarliestHour === null || $dayEarliestHour < $globalEarliestHour) {
        $globalEarliestHour = $dayEarliestHour;
    }
    if ($globalLatestHour === null || $dayLatestHour > $globalLatestHour) {
        $globalLatestHour = $dayLatestHour;
    }
}

// Create 10-minute grid from global earliest hour to latest hour
$startTime = \Carbon\Carbon::createFromTime($globalEarliestHour, 0, 0);
$endTime = \Carbon\Carbon::createFromTime($globalLatestHour, 59, 59); // End of the last hour

// Generate all 10-minute slots
$timeSlots = [];
$current = $startTime->copy();
while ($current->lt($endTime)) {
    $timeSlots[] = $current->copy();
    $current->addMinutes(10);
}

// Check if this is a multi-day event
$isMultiDay = count($eventsByDay) > 1;

// Determine styling based on context
$isPdf = isset($isPdf) && $isPdf;
$containerClass = $isPdf ? '' : 'event-overview-container';
$tableClass = $isPdf ? '' : 'overview-table';
$daySectionClass = $isPdf ? '' : 'day-section';
$dayHeaderClass = $isPdf ? '' : 'day-header';

$exploreLabel = \App\Support\ProgramCatalog::displayName(\App\Support\ProgramCatalog::EXPLORE);
$challengeLabel = \App\Support\ProgramCatalog::displayName(\App\Support\ProgramCatalog::CHALLENGE);
$future8Label = \App\Support\ProgramCatalog::displayName('FUTURE_8');
$challengeFieldColumn = \App\Support\OverviewPlanStyle::fieldOverviewColumn(\App\Enums\FirstProgram::CHALLENGE->value);
$futureFieldColumn = \App\Support\OverviewPlanStyle::fieldOverviewColumn(\App\Enums\FirstProgram::FUTURE_8->value);
@endphp

<div class="{{ $containerClass }}">
    @foreach($eventsByDay as $dayKey => $dayData)
        @if($isMultiDay)
        <details class="{{ $daySectionClass }}" open>
            <!-- Day Header: one accordion per day -->
            <summary class="{{ $dayHeaderClass }}">
                {{ $dayData['date']->locale('de')->isoFormat('dddd, DD.MM.YYYY') }}
            </summary>
        @else
        <div class="{{ $daySectionClass }}">
        @endif

            <!-- Time Grid Layout -->
            <div class="table-container">
                <table class="{{ $tableClass }}">
                    <thead>
                        <tr>
                            <th class="time-column">Zeit</th>
                            @php
                                // Group columns for header merging
                                $hasAllgemein2 = in_array('Allgemein-2', $columnNames);
                                $hasExplore = in_array('Explore', $columnNames);
                                $hasAllgemein3 = in_array('Allgemein-3', $columnNames);
                                $hasChallenge = in_array('Challenge', $columnNames);
                                $hasRobotGame = in_array($challengeFieldColumn, $columnNames);
                                $hasLiveChallenge = in_array('Live Challenge', $columnNames);
                                $hasAllgemein4 = in_array('Allgemein-4', $columnNames);
                                $hasFuture8 = in_array('Future 8+', $columnNames);
                                $hasGame = in_array($futureFieldColumn, $columnNames);
                                $hasFutureActivity = in_array(\App\Support\OverviewPlanStyle::FUTURE_ACTIVITY_COLUMN, $columnNames);
                                
                                // Count columns for each merged group
                                $exploreColumns = 0;
                                $challengeColumns = 0;
                                $future8Columns = 0;
                                
                                if ($hasAllgemein2) $exploreColumns++;
                                if ($hasExplore) $exploreColumns++;
                                
                                if ($hasAllgemein3) $challengeColumns++;
                                if ($hasChallenge) $challengeColumns++;
                                if ($hasRobotGame) $challengeColumns++;
                                if ($hasLiveChallenge) $challengeColumns++;

                                if ($hasAllgemein4) $future8Columns++;
                                if ($hasFuture8) $future8Columns++;
                                if ($hasGame) $future8Columns++;
                                if ($hasFutureActivity) $future8Columns++;
                            @endphp
                            
                            @foreach($columnNames as $columnName)
                                @if($columnName === 'Allgemein')
                                    <th class="column-header">{{ $columnName }}</th>
                                @elseif($columnName === 'Allgemein-2' && $hasAllgemein2)
                                    @if($hasExplore)
                                        <th colspan="{{ $exploreColumns }}" class="column-header merged-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath(\App\Support\ProgramCatalog::EXPLORE, 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $exploreLabel }}">
                                                <span style="vertical-align: middle;">{{ $exploreLabel }}</span>
                                            </div>
                                        </th>
                                    @else
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === 'Explore' && $hasExplore)
                                    @if(!$hasAllgemein2)
                                        <th class="column-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath(\App\Support\ProgramCatalog::EXPLORE, 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $exploreLabel }}">
                                                <span style="vertical-align: middle;">{{ $exploreLabel }}</span>
                                            </div>
                                        </th>
                                    @endif
                                @elseif($columnName === 'Allgemein-3' && $hasAllgemein3)
                                    @if($challengeColumns > 1)
                                        <th colspan="{{ $challengeColumns }}" class="column-header merged-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath(\App\Support\ProgramCatalog::CHALLENGE, 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $challengeLabel }}">
                                                <span style="vertical-align: middle;">{{ $challengeLabel }}</span>
                                            </div>
                                        </th>
                                    @else
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === 'Challenge' && $hasChallenge)
                                    @if(!$hasAllgemein3 && !$hasRobotGame && !$hasLiveChallenge)
                                        <th class="column-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath(\App\Support\ProgramCatalog::CHALLENGE, 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $challengeLabel }}">
                                                <span style="vertical-align: middle;">{{ $challengeLabel }}</span>
                                            </div>
                                        </th>
                                    @endif
                                @elseif($columnName === $challengeFieldColumn && $hasRobotGame)
                                    @if(!$hasAllgemein3 && !$hasChallenge && !$hasLiveChallenge)
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === 'Live Challenge' && $hasLiveChallenge)
                                    @if(!$hasAllgemein3 && !$hasChallenge && !$hasRobotGame)
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === 'Allgemein-4' && $hasAllgemein4)
                                    @if($future8Columns > 1)
                                        <th colspan="{{ $future8Columns }}" class="column-header merged-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath('FUTURE_8', 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $future8Label }}">
                                                <span style="vertical-align: middle;">{{ $future8Label }}</span>
                                            </div>
                                        </th>
                                    @else
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === 'Future 8+' && $hasFuture8)
                                    @if(!$hasAllgemein4 && !$hasGame && !$hasFutureActivity)
                                        <th class="column-header" style="vertical-align: middle;">
                                            <div style="display: flex; align-items: center; justify-content: center;">
                                                <img src="{{ asset('flow/' . basename(\App\Support\ProgramCatalog::logoPath('FUTURE_8', 'v'))) }}" style="height: 40px; width: auto; margin-right: 5px; vertical-align: middle;" alt="{{ $future8Label }}">
                                                <span style="vertical-align: middle;">{{ $future8Label }}</span>
                                            </div>
                                        </th>
                                    @endif
                                @elseif($columnName === $futureFieldColumn && $hasGame)
                                    @if(!$hasAllgemein4 && !$hasFuture8 && !$hasFutureActivity)
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @elseif($columnName === \App\Support\OverviewPlanStyle::FUTURE_ACTIVITY_COLUMN && $hasFutureActivity)
                                    @if(!$hasAllgemein4 && !$hasFuture8 && !$hasGame)
                                        <th class="column-header">{{ $columnName }}</th>
                                    @endif
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $allEvents = collect($dayData['events']);
                            
                            // Pre-calculate all events with their rowspan
                            $eventsWithRowspan = [];
                            foreach($allEvents as $event) {
                                $duration = $event['earliest_start']->diffInMinutes($event['latest_end']);
                                $rowspan = max(1, ceil($duration / 10));
                                $eventsWithRowspan[] = [
                                    'event' => $event,
                                    'rowspan' => $rowspan,
                                    'start_slot' => $event['earliest_start']->format('H:i')
                                ];
                            }
                            
                            // Track occupied cells (column => end time slot index)
                            $occupiedCells = [];
                        @endphp
                        
                        @foreach($dayData['timeSlots'] as $index => $slot)
                            @php
                                $isFullHour = $slot->minute == 0;
                                $timeLabel = $isFullHour ? $slot->format('H:i') : '';
                                $slotTime = $slot->format('H:i');
                            @endphp

                            <tr class="time-row" style="{{ !$isPdf ? 'height: 24px;' : '' }}">
                                @if($isFullHour)
                                    <td rowspan="6" class="time-cell" style="{{ !$isPdf ? 'height: 24px;' : '' }}">{{ $timeLabel }}</td>
                                @endif
                                
                                @foreach($columnNames as $columnName)
                                    @php
                                        // Skip if this cell is occupied by a rowspan from a previous row
                                        if (isset($occupiedCells[$columnName]) && $occupiedCells[$columnName] > $index) {
                                            continue;
                                        }
                                        
                                        // Find events for this column - use pre-assigned column from controller
                                        $columnEvents = collect($eventsWithRowspan)->filter(function($item) use ($slotTime, $columnName) {
                                            $eventAssignedColumn = $item['event']['assigned_column'] ?? 'Allgemein';
                                            
                                            // Only check events that match this column
                                            if ($eventAssignedColumn !== $columnName) {
                                                return false;
                                            }
                                            
                                            // Check time slot matching - handle 5-minute grid activities on 10-minute template grid
                                            $slotTimeStr = is_object($slotTime) ? $slotTime->format('H:i') : $slotTime;
                                            $startSlotStr = is_object($item['start_slot']) ? $item['start_slot']->format('H:i') : $item['start_slot'];
                                            
                                            // Check if activity starts in current 10-minute slot OR in the next 5-minute slot
                                            $slotTimeObj = is_object($slotTime) ? $slotTime : \Carbon\Carbon::createFromFormat('H:i', $slotTime);
                                            $nextSlotTime = $slotTimeObj->copy()->addMinutes(5);
                                            $nextSlotTimeStr = $nextSlotTime->format('H:i');
                                            
                                            $matches = ($startSlotStr == $slotTimeStr) || ($startSlotStr == $nextSlotTimeStr);
                                            
                                            return $matches;
                                        });
                                        
                                        if ($columnEvents->count() > 0) {
                                            $event = $columnEvents->first()['event'];
                                            $rowspan = $columnEvents->first()['rowspan'];
                                            
                                            // Mark this column as occupied for the next N-1 rows
                                            $occupiedCells[$columnName] = $index + $rowspan;
                                            
                                            // Get color based on the event's assigned column
                                            $eventAssignedColumn = $event['assigned_column'] ?? 'Allgemein';
                                            $colors = \App\Support\OverviewPlanStyle::cellColors($eventAssignedColumn);
                                            
                                            $startTime = $event['earliest_start']->format('H:i');
                                            $endTime = $event['latest_end']->format('H:i');
                                        }
                                    @endphp
                                    
                                    @if($columnEvents->count() > 0)
                                        <td rowspan="{{ $rowspan }}" class="activity-cell" style="background-color: {{ $colors['bg'] }}; border-left: 3px solid {{ $colors['border'] }}; {{ !$isPdf ? 'height: 24px; overflow: hidden; line-height: 1.1;' : '' }}">
                                            {{ $event['group_name'] }}{{ !$isPdf ? ' ' : '<br>' }}<span class="activity-time">{{ $startTime }} - {{ $endTime }}</span>
                                        </td>
                                    @else
                                        <td class="empty-cell" style="{{ !$isPdf ? 'height: 24px;' : '' }}"></td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @if($isMultiDay)
        </details>
        @else
        </div>
        @endif
    @endforeach
</div>

@if(!$isPdf)
<style>

/* Two-day events: one accordion per day, open by default. */
details.day-section > summary.day-header {
    cursor: pointer;
    list-style: none;
    display: flex;
    align-items: center;
    gap: 8px;
    user-select: none;
}
details.day-section > summary.day-header::-webkit-details-marker {
    display: none;
}
details.day-section > summary.day-header::before {
    content: '\25B8';
    display: inline-block;
    transition: transform 0.15s ease;
}
details.day-section[open] > summary.day-header::before {
    transform: rotate(90deg);
}
details.day-section:not([open]) > summary.day-header {
    margin-bottom: 0;
}
.event-overview-container {
    font-family: sans-serif;
    line-height: 1.6;
    color: #333;
}

.day-section {
    margin-bottom: 30px;
    page-break-inside: avoid;
}

.day-header {
    background-color: #34495e;
    color: white;
    padding: 8px 12px;
    margin: 0 0 10px 0;
    font-size: 16px;
    border-radius: 3px;
}

.table-container {
    overflow-x: auto;
    border: 1px solid #ddd;
    border-radius: 3px;
}

.overview-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    font-size: 12px;
}

.overview-table th {
    background-color: #f8f9fa;
    padding: 8px 4px;
    border: 1px solid #ddd;
    font-weight: bold;
    text-align: center;
}

.time-column {
    width: 10%;
    background-color: #f8f9fa;
}

.column-header {
    background-color: white;
    font-weight: bold;
    text-align: center;
    padding: 8px 4px;
    font-size: 12px;
}

.overview-table td {
    padding: 4px;
    border: 1px solid #ddd;
    vertical-align: top;
    white-space: pre-line;
}

.time-cell {
    background-color: #f8f9fa;
    font-weight: bold;
    text-align: center;
}

.activity-cell {
    background-color: white;
    font-weight: normal;
}

.activity-time {
    font-weight: normal;
    font-size: 10px;
}

.empty-cell {
    background-color: #f9f9f9;
}

.time-row:hover {
    background-color: #f5f5f5;
}

.activity-cell:hover {
    background-color: #e8f4fd;
}

/* Responsive adjustments */
@media (max-width: 768px) {
    .overview-table {
        font-size: 10px;
    }
    
    .overview-table th,
    .overview-table td {
        padding: 2px;
    }
}
</style>
@endif
