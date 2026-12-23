<?php

namespace Tests\Unit;

use App\Scor\JuryResultPdf;
use stdClass;
use Tests\TestCase;

class JuryResultPdfTest extends TestCase
{
    public function test_the_sheet_marks_the_chosen_level_and_keeps_the_outstanding_reason(): void
    {
        $project = $this->item(1, 10, 'Projekt', 'rubric', 'Das Team erläutert klar, wie die Projektpfade die Entwicklung der Projektidee beeinflusst haben.', true, 'ENTDECKEN: Wie setzte sich das Team mit dem Projektpfad auseinander?');
        $plain = $this->item(2, 10, 'Projekt', 'rubric', 'Das Team stellt zur Anschaulichkeit Grafiken, Modelle oder Prototypen bereit.', false, 'MITTEILEN: Wie präsentierte das Team seine Projektarbeit?');
        $praise = $this->item(3, 30, 'Feedback Projekt', 'feedback', 'ANERKENNUNG: Das habt ihr toll gemacht…', false, '');
        $next = $this->item(4, 30, 'Feedback Projekt', 'feedback', 'EMPFEHLUNGEN: Denkt als nächstes über Folgendes nach…', false, '');

        $pages = app(JuryResultPdf::class)->compose([$project, $plain, $praise, $next], [
            'values' => ['1' => 4, '2' => 2],
            'comments' => ['1' => 'Die Quellen waren selbst gewählt und geprüft.'],
            'texts' => ['3' => 'Die Präsentation war klar.', '4' => 'Die nächsten Nutzer noch benennen.'],
        ]);

        $discover = $pages['rubrics'][0]['groups'][0]['rows'][0];
        $this->assertTrue($discover['core']);
        $this->assertSame(4, $discover['level']);
        $this->assertSame('Die Quellen waren selbst gewählt und geprüft.', $discover['comment']);
        $this->assertSame(2, $pages['rubrics'][0]['groups'][1]['rows'][0]['level']);
        $this->assertSame('Feedback zum Projekt', $pages['feedback'][0]['title']);
        $this->assertSame('Die Präsentation war klar.', $pages['feedback'][0]['praise']);
        $this->assertSame('Die nächsten Nutzer noch benennen.', $pages['feedback'][0]['next']);

        $pdf = app(JuryResultPdf::class)->render(array_merge($pages, [
            'teamNumber' => '118',
            'teamName' => 'Goldkäfer',
            'juryGroup' => '2',
        ]));

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(3, $this->pageCount($pdf));
    }

    public function test_every_sheet_keeps_its_own_page_and_long_text_continues_on_an_extra_page(): void
    {
        $project = $this->item(1, 10, 'Projekt', 'rubric', 'Das Team erläutert klar, wie die Projektpfade die Entwicklung der Projektidee beeinflusst haben.', false, 'ENTDECKEN');
        $praise = $this->item(3, 30, 'Feedback Projekt', 'feedback', 'ANERKENNUNG', false, '');
        $next = $this->item(4, 30, 'Feedback Projekt', 'feedback', 'EMPFEHLUNGEN', false, '');
        $pages = app(JuryResultPdf::class)->compose([$project, $praise, $next], [
            'values' => ['1' => 4],
            'comments' => ['1' => str_repeat('Sehr gründlich recherchiert und klar erklärt. ', 20)],
            'texts' => ['3' => 'Gut.', '4' => 'Weiter so.'],
        ]);

        $pdf = app(JuryResultPdf::class)->render(array_merge($pages, [
            'teamNumber' => '8017',
            'teamName' => 'Goethes Entwurf',
            'juryGroup' => '–',
        ]));

        $this->assertSame(4, $this->pageCount($pdf));
    }

    private function pageCount(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
    }

    private function item(int $id, int $section, string $title, string $kind, string $label, bool $core, string $group): object
    {
        $item = new stdClass();
        $item->id = $id;
        $item->section_id = $section;
        $item->section_title = $title;
        $item->section_kind = $kind;
        $item->label = $label;
        $item->core_value = $core;
        $item->config = json_encode(['group' => $group]);

        return $item;
    }
}
