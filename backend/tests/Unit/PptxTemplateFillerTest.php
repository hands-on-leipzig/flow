<?php

namespace Tests\Unit;

use App\Pptx\PptxTemplateFiller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

class PptxTemplateFillerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    #[Test]
    public function it_replaces_a_placeholder_inside_one_run_and_keeps_the_formatting(): void
    {
        $template = $this->pptx(['<a:r><a:rPr b="1"/><a:t>Willkommen zu {{Veranstaltung}}!</a:t></a:r>']);

        [$xml, $report] = $this->fill($template, ['Veranstaltung' => 'Regio Leipzig']);

        $this->assertStringContainsString('<a:rPr b="1"/><a:t>Willkommen zu Regio Leipzig!</a:t>', $xml);
        $this->assertSame(['Veranstaltung'], $report['replaced']);
        $this->assertSame([], $report['unknown']);
    }

    #[Test]
    public function italic_tags_in_a_value_become_italic_runs(): void
    {
        $template = $this->pptx(['<a:r><a:rPr b="1"/><a:t>Willkommen bei {{Challenge.Name}}!</a:t></a:r>']);

        [$xml] = $this->fill($template, ['Challenge.Name' => '<i>FIRST</i> LEGO League Challenge']);

        $this->assertStringContainsString(
            '<a:r><a:rPr b="1"/><a:t>Willkommen bei </a:t></a:r><a:r><a:rPr b="1" i="1"/><a:t>FIRST</a:t></a:r>'
            .'<a:r><a:rPr b="1"/><a:t> LEGO League Challenge!</a:t></a:r>',
            $xml,
        );
        $this->assertStringNotContainsString('&lt;i&gt;', $xml);
    }

    #[Test]
    public function it_joins_a_placeholder_split_over_several_runs(): void
    {
        $template = $this->pptx([
            '<a:r><a:rPr lang="de-DE"/><a:t>Am {{Da</a:t></a:r>'
            .'<a:r><a:rPr lang="de-DE" err="1"/><a:t>tum</a:t></a:r>'
            .'<a:r><a:rPr lang="de-DE"/><a:t>}} um {{ zeit.eröffnung }} Uhr</a:t></a:r>',
        ]);

        [$xml, $report] = $this->fill($template, ['Datum' => '14.03.2027', 'Zeit.Eröffnung' => '09:30']);

        $this->assertSame('Am 14.03.2027 um 09:30 Uhr', $this->text($xml));
        $this->assertEqualsCanonicalizing(['Datum', 'zeit.eröffnung'], $report['replaced']);
    }

    #[Test]
    public function it_reports_unknown_placeholders_and_leaves_them_in_place(): void
    {
        $template = $this->pptx(['<a:r><a:t>{{Gibt.Es.Nicht}} und {{Veranstaltung}}</a:t></a:r>']);

        [$xml, $report] = $this->fill($template, ['Veranstaltung' => 'A & B <C>']);

        $this->assertSame('{{Gibt.Es.Nicht}} und A & B <C>', $this->text($xml));
        $this->assertStringContainsString('A &amp; B &lt;C&gt;', $xml);
        $this->assertSame(['Gibt.Es.Nicht'], $report['unknown']);
    }

    #[Test]
    public function it_lists_the_placeholders_of_a_template(): void
    {
        $template = $this->pptx(['<a:r><a:t>{{A}} {{B}}</a:t></a:r>', '<a:r><a:t>{{A}}</a:t></a:r>']);

        $this->assertSame(['B', 'A'], (new PptxTemplateFiller)->placeholdersIn($template));
    }

    #[Test]
    public function it_repeats_a_table_row_per_list_entry_and_keeps_other_rows(): void
    {
        $table = '<a:tbl><a:tr h="1"><a:tc><a:txBody><a:p><a:r><a:t>Team</a:t></a:r></a:p></a:txBody></a:tc></a:tr>'
            .'<a:tr h="2"><a:tc><a:txBody><a:p><a:r><a:t>{{Team.Nummer}}</a:t></a:r></a:p></a:txBody></a:tc>'
            .'<a:tc><a:txBody><a:p><a:r><a:t>{{Team.Name}} ({{Veranstaltung}})</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl>';
        $template = $this->pptx([], $table);

        [$xml, $report] = $this->fill($template, ['Veranstaltung' => 'Regio'], [
            'Team' => [['Name' => 'Bots', 'Nummer' => '101'], ['Name' => 'Bricks', 'Nummer' => '102']],
        ]);

        $this->assertSame(3, substr_count($xml, '<a:tr '));
        $this->assertSame('Team101Bots (Regio)102Bricks (Regio)', $this->text($xml));
        $this->assertSame([], $report['unknown']);
    }

    #[Test]
    public function it_takes_the_longest_list_prefix(): void
    {
        $template = $this->pptx(['<a:r><a:t>{{Challenge.Team.Name}}</a:t></a:r>']);

        [$xml] = $this->fill($template, [], [
            'Team' => [['Name' => 'alle']],
            'Challenge.Team' => [['Name' => 'C1'], ['Name' => 'C2']],
        ]);

        $this->assertSame('C1C2', $this->text($xml));
    }

    #[Test]
    public function an_empty_list_leaves_one_blank_entry(): void
    {
        $template = $this->pptx(['<a:r><a:t>Helfer: {{Helfer.Name}}</a:t></a:r>']);

        [$xml, $report] = $this->fill($template, [], ['Helfer' => []]);

        $this->assertSame(1, substr_count($xml, '<a:p>'));
        $this->assertSame('Helfer: ', $this->text($xml));
        $this->assertSame([], $report['unknown']);
    }

    #[Test]
    public function an_unknown_list_field_is_reported(): void
    {
        $template = $this->pptx(['<a:r><a:t>{{Team.Name}} {{Team.Schuhgröße}}</a:t></a:r>']);

        [, $report] = $this->fill($template, [], ['Team' => [['Name' => 'A'], ['Name' => 'B']]]);

        $this->assertSame(['Team.Schuhgröße'], $report['unknown']);
    }

    #[Test]
    public function it_swaps_a_picture_and_fits_several_images_side_by_side(): void
    {
        // Frame 1000 x 500 at (100, 200). Images: 200x100 (wide) and 100x100 (square).
        $template = $this->pptxWithPicture('{{Logos}}', 100, 200, 1000, 500);

        $target = $this->tmp();
        $report = (new PptxTemplateFiller)->fill($template, $target, [], [], [
            'Logos' => [$this->png(200, 100), $this->png(100, 100)],
        ]);

        $zip = new ZipArchive;
        $zip->open($target);
        $slide = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $rels = (string) $zip->getFromName('ppt/slides/_rels/slide1.xml.rels');
        $types = (string) $zip->getFromName('[Content_Types].xml');
        $mediaCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $mediaCount += str_starts_with((string) $zip->getNameIndex($i), 'ppt/media/flow_') ? 1 : 0;
        }
        $zip->close();

        $this->assertSame(['Logos'], $report['replaced']);
        $this->assertSame(2, substr_count($slide, '<p:pic>'));
        // Slot width 500, 8% gap -> 460 available. Wide: 460x230 centered in slot 1.
        $this->assertStringContainsString('<a:off x="120" y="335"/><a:ext cx="460" cy="230"/>', $slide);
        // Square: 460x460 centered in slot 2.
        $this->assertStringContainsString('<a:off x="620" y="220"/><a:ext cx="460" cy="460"/>', $slide);
        $this->assertStringContainsString('r:embed="rIdFlow1"', $slide);
        $this->assertStringContainsString('r:embed="rIdFlow2"', $slide);
        $this->assertStringNotContainsString('a:srcRect', $slide);
        $this->assertStringContainsString('Id="rIdFlow1"', $rels);
        $this->assertStringContainsString('Id="rId1"', $rels);
        $this->assertStringContainsString('Extension="png"', $types);
        $this->assertSame(2, $mediaCount);
        $this->assertSame(2, substr_count($slide, 'id="5"') + substr_count($slide, 'id="6"'));
    }

    #[Test]
    public function a_text_box_holding_only_an_image_placeholder_becomes_the_image(): void
    {
        $box = '<p:sp><p:nvSpPr><p:cNvPr id="12" name="Textfeld 11"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>'
            .'<p:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="400" cy="100"/></a:xfrm></p:spPr>'
            .'<p:txBody><a:bodyPr/><a:p><a:r><a:t>{{</a:t></a:r><a:r><a:t>Logos.Programme</a:t></a:r><a:r><a:t>}}</a:t></a:r></a:p></p:txBody></p:sp>'
            .'<p:sp><p:nvSpPr><p:cNvPr id="13" name="Textfeld 12"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>'
            .'<p:spPr><a:xfrm><a:off x="0" y="500"/><a:ext cx="400" cy="100"/></a:xfrm></p:spPr>'
            .'<p:txBody><a:bodyPr/><a:p><a:r><a:t>Logos: {{Logos.Programme}}</a:t></a:r></a:p></p:txBody></p:sp>';
        $template = $this->pptxWithPicture('Automatisch generierte Beschreibung', 0, 0, 10, 10, $box);

        [$xml, $report] = $this->fill($template, [], [], ['Logos.Programme' => [$this->png(100, 50), $this->png(50, 50)]]);

        // The box becomes two pictures; the original picture (no placeholder) stays.
        $this->assertSame(3, substr_count($xml, '<p:pic>'));
        $this->assertStringNotContainsString('Textfeld 11"><', $xml);
        $this->assertStringContainsString('<a:off x="8" y="4"/><a:ext cx="184" cy="92"/>', $xml);
        // Text around the placeholder keeps the box: reported, not swapped.
        $this->assertStringContainsString('Logos: {{Logos.Programme}}', $xml);
        $this->assertSame(['Logos.Programme'], $report['unknown']);
        $this->assertSame(['Logos.Programme'], $report['replaced']);
    }

    #[Test]
    public function a_picture_without_image_is_removed_and_an_unknown_one_stays(): void
    {
        $empty = $this->pptxWithPicture('{{QR.WLAN}}', 0, 0, 100, 100);
        [$xml, $report] = $this->fill($empty, [], [], ['QR.WLAN' => []]);
        $this->assertStringNotContainsString('<p:pic>', $xml);
        $this->assertSame(['QR.WLAN'], $report['replaced']);

        $unknown = $this->pptxWithPicture('{{Logo.Mond}}', 0, 0, 100, 100);
        [$xml, $report] = $this->fill($unknown, [], [], ['Logos' => [$this->png(10, 10)]]);
        $this->assertStringContainsString('<p:pic>', $xml);
        $this->assertSame(['Logo.Mond'], $report['unknown']);
    }

    #[Test]
    public function it_repeats_a_table_column_per_group_with_one_paragraph_per_member(): void
    {
        $table = '<a:tbl><a:tblGrid><a:gridCol w="1000"/><a:gridCol w="6000"/></a:tblGrid>'
            .'<a:tr h="1"><a:tc><a:txBody><a:p><a:r><a:t>Gruppe</a:t></a:r></a:p></a:txBody></a:tc>'
            .'<a:tc><a:txBody><a:p><a:r><a:t>{{Challenge.Jury.Gruppe}}</a:t></a:r></a:p></a:txBody></a:tc></a:tr>'
            .'<a:tr h="1"><a:tc><a:txBody><a:p><a:r><a:t>Wer</a:t></a:r></a:p></a:txBody></a:tc>'
            .'<a:tc><a:txBody><a:p><a:pPr><a:buChar char="•"/></a:pPr><a:r><a:t>{{Challenge.Jury.Name}}</a:t></a:r></a:p>'
            .'<a:p><a:r><a:t>{{Veranstaltung}}</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl>';
        $template = $this->pptx([], $table);

        [$xml, $report] = $this->fill($template, ['Veranstaltung' => 'Chur'], [], [], [
            'Challenge.Jury' => [
                ['Gruppe' => 'Jury-Gruppe 1', 'Name' => ['Anna Meier', 'Ben Kurz']],
                ['Gruppe' => 'Jury-Gruppe 2', 'Name' => ['Carla Roth']],
                ['Gruppe' => 'Jury-Gruppe 3', 'Name' => []],
            ],
        ]);

        $this->assertSame(1, substr_count($xml, '<a:gridCol w="1000"/>'));
        $this->assertSame(3, substr_count($xml, '<a:gridCol w="2000"/>'));
        $this->assertSame(
            'GruppeJury-Gruppe 1Jury-Gruppe 2Jury-Gruppe 3'
            .'WerAnna MeierBen KurzChurCarla RothChurChur',
            $this->text($xml),
        );
        // Three members keep the bullet, the empty group keeps one blank bullet.
        $this->assertSame(4, preg_match_all('#<a:buChar char="•"/>#', $xml));
        $this->assertSame([], $report['unknown']);
    }

    #[Test]
    public function it_joins_members_with_commas_outside_tables_and_keeps_one_blank_column_for_no_groups(): void
    {
        $table = '<a:tbl><a:tblGrid><a:gridCol w="3000"/></a:tblGrid>'
            .'<a:tr h="1"><a:tc><a:txBody><a:p><a:r><a:t>{{Explore.Gutachter.Gruppe}}</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl>';
        $template = $this->pptx(['<a:r><a:t>{{Challenge.Jury.Gruppe}}: {{Challenge.Jury.Name}}</a:t></a:r>'], $table);

        [$xml] = $this->fill($template, [], [], [], [
            'Challenge.Jury' => [
                ['Gruppe' => 'Jury-Gruppe 1', 'Name' => ['Anna Meier', 'Ben Kurz']],
                ['Gruppe' => 'Jury-Gruppe 2', 'Name' => ['Carla Roth']],
            ],
            'Explore.Gutachter' => [],
        ]);

        $this->assertSame('Jury-Gruppe 1: Anna Meier, Ben KurzJury-Gruppe 2: Carla Roth', $this->text($xml));
        $this->assertSame(1, substr_count($xml, '<a:gridCol w="3000"/>'));
    }

    #[Test]
    public function it_repeats_a_smartart_entry_with_its_sub_points_and_lets_powerpoint_redraw(): void
    {
        $t = fn (string $text) => '<dgm:t><a:bodyPr/><a:lstStyle/><a:p><a:r><a:t>'.$text.'</a:t></a:r></a:p></dgm:t>';
        $data = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<dgm:dataModel xmlns:dgm="http://schemas.openxmlformats.org/drawingml/2006/diagram" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><dgm:ptLst>'
            .'<dgm:pt modelId="{D}" type="doc"><dgm:prSet/></dgm:pt>'
            .'<dgm:pt modelId="{T}"><dgm:prSet/>'.$t('Teams in {{Veranstaltung}}').'</dgm:pt>'
            .'<dgm:pt modelId="{N}"><dgm:prSet/>'.$t('{{Challenge.Team.Name}}').'</dgm:pt>'
            .'<dgm:pt modelId="{C}"><dgm:prSet/>'.$t('{{Challenge.Team.Nummer}}').'</dgm:pt>'
            .'<dgm:pt modelId="{P1}" type="parTrans" cxnId="{X1}"/><dgm:pt modelId="{S1}" type="sibTrans" cxnId="{X1}"/>'
            .'<dgm:pt modelId="{P2}" type="parTrans" cxnId="{X2}"/><dgm:pt modelId="{S2}" type="sibTrans" cxnId="{X2}"/>'
            .'<dgm:pt modelId="{R}" type="pres"><dgm:prSet presAssocID="{N}"/></dgm:pt>'
            .'</dgm:ptLst><dgm:cxnLst>'
            .'<dgm:cxn modelId="{X0}" srcId="{D}" destId="{T}" srcOrd="0" destOrd="0"/>'
            .'<dgm:cxn modelId="{X1}" srcId="{D}" destId="{N}" srcOrd="1" destOrd="0" parTransId="{P1}" sibTransId="{S1}"/>'
            .'<dgm:cxn modelId="{X2}" srcId="{N}" destId="{C}" srcOrd="0" destOrd="0" parTransId="{P2}" sibTransId="{S2}"/>'
            .'<dgm:cxn modelId="{X3}" type="presOf" srcId="{N}" destId="{R}" srcOrd="0" destOrd="0"/>'
            .'</dgm:cxnLst><dgm:bg/><dgm:whole/><dgm:extLst><a:ext uri="http://schemas.microsoft.com/office/drawing/2008/diagram">'
            .'<dsp:dataModelExt xmlns:dsp="http://schemas.microsoft.com/office/drawing/2008/diagram" relId="rId7"/></a:ext></dgm:extLst></dgm:dataModel>';
        $template = $this->pptx(['<a:r><a:t>Folie</a:t></a:r>']);
        $zip = new ZipArchive;
        $zip->open($template);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Override PartName="/ppt/diagrams/drawing1.xml" ContentType="application/vnd.ms-office.drawingml.diagramDrawing+xml"/></Types>');
        $zip->addFromString('ppt/diagrams/data1.xml', $data);
        $zip->addFromString('ppt/diagrams/drawing1.xml', '<dsp:drawing xmlns:dsp="http://schemas.microsoft.com/office/drawing/2008/diagram"/>');
        $slide = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $step = '<p:par><p:cTn id="3" fill="hold"><p:childTnLst><p:par><p:cTn id="4" presetID="1" presetClass="entr" nodeType="clickEffect">'
            .'<p:childTnLst><p:set><p:cBhvr><p:cTn id="5" dur="1"/><p:tgtEl><p:spTgt spid="4"><p:graphicEl><a:dgm id="{R}"/></p:graphicEl></p:spTgt></p:tgtEl>'
            .'</p:cBhvr></p:set></p:childTnLst></p:cTn></p:par></p:childTnLst></p:cTn></p:par>';
        $timing = '<p:timing><p:tnLst><p:par><p:cTn id="1" nodeType="tmRoot"><p:childTnLst><p:seq><p:cTn id="2" nodeType="mainSeq"><p:childTnLst>'
            .$step.'</p:childTnLst></p:cTn></p:seq></p:childTnLst></p:cTn></p:par></p:tnLst></p:timing>';
        $zip->addFromString('ppt/slides/slide1.xml', str_replace('</p:cSld>', '</p:cSld>'.$timing, $slide));
        $zip->addFromString('ppt/slides/_rels/slide1.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/diagramData" Target="../diagrams/data1.xml"/>'
            .'<Relationship Id="rId7" Type="http://schemas.microsoft.com/office/2007/relationships/diagramDrawing" Target="../diagrams/drawing1.xml"/></Relationships>');
        $zip->close();

        $target = $this->tmp();
        $report = (new PptxTemplateFiller)->fill($template, $target, ['Veranstaltung' => 'Chur'], [
            'Challenge.Team' => [['Name' => 'Bots', 'Nummer' => '1'], ['Name' => 'Bricks', 'Nummer' => '2']],
        ]);

        $zip->open($target);
        $out = (string) $zip->getFromName('ppt/diagrams/data1.xml');
        $this->assertSame('Teams in ChurBots1Bricks2', $this->text($out));
        $this->assertSame(2, substr_count($out, 'type="pres"'), 'Presentation points are copied per team.');
        $this->assertSame(2, substr_count($out, 'type="presOf"'));
        $this->assertStringNotContainsString('dataModelExt', $out);
        $this->assertSame(16, substr_count($out, '<dgm:pt '), 'doc, title, two teams with a sub-point, four transitions and a presentation point each');
        $this->assertSame(1, substr_count($out, '<dgm:pt modelId="{D}"'));
        preg_match_all('#<dgm:cxn modelId="[^"]+" srcId="\{D\}" destId="[^"]+" srcOrd="(\d)"#', $out, $orders);
        $this->assertSame(['0', '1', '2'], $orders[1]);
        // The click step of the animation is repeated per team, aimed at that team's box.
        preg_match_all('#<dgm:pt modelId="(\{[^"]+\})" type="pres">#', $out, $presIds);
        $timing = (string) $zip->getFromName('ppt/slides/slide1.xml');
        preg_match_all('#<a:dgm id="(\{[^"]+\})"/>#', $timing, $targets);
        $this->assertSame($presIds[1], $targets[1]);
        preg_match_all('#<p:cTn id="(\d+)"#', $timing, $ctnIds);
        $this->assertSame($ctnIds[1], array_values(array_unique($ctnIds[1])), 'Animation ids stay unique.');
        $this->assertSame(2, substr_count($timing, 'nodeType="clickEffect"'));
        $this->assertFalse($zip->locateName('ppt/diagrams/drawing1.xml'));
        $this->assertStringNotContainsString('drawing1', (string) $zip->getFromName('[Content_Types].xml'));
        $this->assertStringNotContainsString('diagramDrawing', (string) $zip->getFromName('ppt/slides/_rels/slide1.xml.rels'));
        $zip->close();
        $this->assertSame([], $report['unknown']);
    }

    #[Test]
    public function it_rejects_a_file_that_is_not_a_presentation(): void
    {
        $path = $this->tmp();
        file_put_contents($path, 'kein zip');

        $this->expectException(RuntimeException::class);
        (new PptxTemplateFiller)->fill($path, $this->tmp(), []);
    }

    /**
     * @param  array<string, string>  $values
     * @return array{0: string, 1: array{replaced: list<string>, unknown: list<string>}}
     */
    private function fill(string $template, array $values, array $lists = [], array $images = [], array $groups = []): array
    {
        $target = $this->tmp();
        $report = (new PptxTemplateFiller)->fill($template, $target, $values, $lists, $images, [], $groups);

        $zip = new ZipArchive;
        $zip->open($target);
        $xml = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $zip->close();

        return [$xml, $report];
    }

    private function text(string $xml): string
    {
        preg_match_all('#<a:t>(.*?)</a:t>#s', $xml, $m);

        return html_entity_decode(implode('', $m[1]), ENT_XML1);
    }

    /** A minimal .pptx: one slide, one paragraph per entry. */
    private function pptx(array $paragraphRuns, string $extra = ''): string
    {
        $paragraphs = implode('', array_map(fn ($runs) => "<a:p>{$runs}</a:p>", $paragraphRuns)).$extra;
        $slide = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:cSld><p:spTree><p:sp><p:txBody><a:bodyPr/>'.$paragraphs.'</p:txBody></p:sp></p:spTree></p:cSld></p:sld>';

        $path = $this->tmp();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('ppt/presentation.xml', '<p:presentation/>');
        $zip->addFromString('ppt/slides/slide1.xml', $slide);
        $zip->close();

        return $path;
    }

    /** A slide with one cropped picture whose alt text is $altText. */
    private function pptxWithPicture(string $altText, int $x, int $y, int $cx, int $cy, string $extraShapes = ''): string
    {
        $slide = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/></p:nvGrpSpPr>'
            .'<p:pic><p:nvPicPr><p:cNvPr id="5" name="Grafik 4" descr="'.$altText.'"/><p:cNvPicPr/><p:nvPr/></p:nvPicPr>'
            .'<p:blipFill><a:blip r:embed="rId2"/><a:srcRect l="10"/><a:stretch><a:fillRect/></a:stretch></p:blipFill>'
            .'<p:spPr><a:xfrm><a:off x="'.$x.'" y="'.$y.'"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm>'
            .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>'
            .$extraShapes
            .'</p:spTree></p:cSld></p:sld>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image1.jpeg"/>'
            .'</Relationships>';

        $path = $this->tmp();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('ppt/presentation.xml', '<p:presentation/>');
        $zip->addFromString('ppt/slides/slide1.xml', $slide);
        $zip->addFromString('ppt/slides/_rels/slide1.xml.rels', $rels);
        $zip->close();

        return $path;
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, random_int(0, 255), 80, 120));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function tmp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx-test');
        $this->files[] = $path;

        return $path;
    }
}
