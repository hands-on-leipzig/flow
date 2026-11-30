<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Jurybewertung {{ $teamNumber }} {{ $teamName }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; color: #1c1917; font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 8.5pt; line-height: 1.25; }
        h1 { margin: 0; font-size: 13pt; }
        .meta { width: 100%; border-collapse: collapse; margin: 8px 0 10px; }
        .meta th { width: 22%; padding: 3px 6px; border: 1px solid #d6d3d1; background: #f5f5f4; font-size: 7.5pt; text-align: left; color: #57534e; }
        .meta td { padding: 3px 6px; border: 1px solid #d6d3d1; font-weight: 700; }
        .lead { margin: 0 0 8px; color: #44403c; }
        .levels { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .levels th { width: 25%; padding: 4px; border: 1px solid #d6d3d1; background: #fafaf9; font-size: 7.5pt; }
        .group { margin: 0 0 7px; }
        .group h2 { margin: 0 0 3px; font-size: 8.5pt; }
        .row { display: table; width: 100%; border-collapse: separate; margin: 0 0 3px; }
        .criterion { display: table-cell; width: 58%; vertical-align: middle; padding-right: 6px; }
        .marks { display: table-cell; width: 42%; vertical-align: middle; }
        .marks table { width: 100%; border-collapse: collapse; }
        .marks td { width: 25%; text-align: center; }
        .box { display: inline-block; width: 13px; height: 13px; border: 1.5px solid #292524; line-height: 11px; font-size: 9pt; font-weight: 700; }
        .box.is-on { background: #292524; color: #fff; }
        .box.is-gear { border-radius: 2px; }
        .gear { display: inline-block; margin-right: 3px; font-weight: 700; }
        .comment { margin: 1px 0 4px; padding: 3px 5px; background: #fffbeb; border: 1px solid #f5d98a; }
        .comment b { font-size: 7.5pt; }
        .note { margin-top: 8px; font-size: 7.5pt; color: #57534e; }
        .foot { margin-top: 10px; font-size: 7.5pt; color: #78716c; }
        .page { break-after: page; }
        .feedback { margin: 0 0 12px; }
        .feedback h2 { margin: 0 0 4px; font-size: 11pt; }
        .field { min-height: 68px; margin: 0 0 6px; padding: 5px 6px; border: 1px solid #d6d3d1; }
        .field b { display: block; margin-bottom: 2px; font-size: 8pt; }
        .absent { padding: 6px; background: #f5f5f4; color: #57534e; }
    </style>
</head>
<body>
@foreach ($rubrics as $rubric)
    <section class="page">
        <h1>Bewertung {{ $rubric['title'] }}</h1>
        <table class="meta">
            <tr>
                <th>Teamnr.</th><td>{{ $teamNumber }}</td>
                <th>Teamname</th><td>{{ $teamName }}</td>
                <th>Jurygruppe</th><td>{{ $juryGroup }}</td>
            </tr>
        </table>
        <p class="lead">Die Juror:innen kreuzen in jeder Zeile das erreichte Bewertungsniveau an. Erreicht das Team die Stufe Herausragend, steht die Begründung darunter.</p>
        <table class="levels">
            <tr>
                @foreach ($levels as $level)
                    <th>{{ $level['label'] }} ({{ $level['value'] }} {{ $level['value'] === 1 ? 'Punkt' : 'Punkte' }})</th>
                @endforeach
            </tr>
        </table>
        @if ($rubric['disabled'])
            <p class="absent">Diese Kategorie wurde nicht bewertet.</p>
        @else
            @foreach ($rubric['groups'] as $group)
                <div class="group">
                    <h2>{{ $group['title'] }}</h2>
                    @foreach ($group['rows'] as $row)
                        <div class="row">
                            <div class="criterion">
                                @if ($row['core'])<span class="gear" title="Grundwerte">⚙</span>@endif
                                {{ $row['text'] }}
                            </div>
                            <div class="marks">
                                <table>
                                    <tr>
                                        @foreach ($levels as $level)
                                            <td><span class="box {{ $row['level'] === $level['value'] ? 'is-on' : '' }} {{ $row['core'] ? 'is-gear' : '' }}">{{ $row['level'] === $level['value'] ? '✓' : '' }}</span></td>
                                        @endforeach
                                    </tr>
                                </table>
                            </div>
                        </div>
                        @if ($row['level'] === 4)
                            <div class="comment"><b>Herausragend</b> {{ $row['comment'] !== '' ? $row['comment'] : '–' }}</div>
                        @endif
                    @endforeach
                </div>
            @endforeach
        @endif
        <p class="note">{{ \App\Scor\FutureJuryCatalog::CORE_VALUES_NOTE }}</p>
        <p class="foot">{{ $eventName }} · ©2026 FIRST und die LEGO Group</p>
    </section>
@endforeach

<section>
    <h1>Juryfeedback</h1>
    <table class="meta">
        <tr>
            <th>Teamnr.</th><td>{{ $teamNumber }}</td>
            <th>Teamname</th><td>{{ $teamName }}</td>
            <th>Jurygruppe</th><td>{{ $juryGroup }}</td>
        </tr>
    </table>
    <p class="lead">Pro Feld ist mindestens ein Kommentar erforderlich. Die Bögen gehen nach dem Event an das Team.</p>
    @forelse ($feedback as $block)
        <div class="feedback">
            <h2>{{ $block['title'] }}</h2>
            @if ($block['disabled'])
                <p class="absent">Nicht bewertet.</p>
            @else
                <div class="field"><b>Anerkennung: Das habt ihr toll gemacht …</b>{{ $block['praise'] !== '' ? $block['praise'] : '–' }}</div>
                <div class="field"><b>Empfehlungen: Denkt als nächstes über Folgendes nach …</b>{{ $block['next'] !== '' ? $block['next'] : '–' }}</div>
            @endif
        </div>
    @empty
        <p class="absent">Kein Feedback erfasst.</p>
    @endforelse
    <p class="foot">{{ $eventName }} · ©2026 FIRST und die LEGO Group</p>
</section>
</body>
</html>
