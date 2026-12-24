<?php

namespace Tests\Unit;

use App\Pptx\PptxTemplateFiller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class PptxSlideMarkersTest extends TestCase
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
    public function a_slide_is_repeated_per_list_entry_in_place(): void
    {
        $template = $this->package([
            'Titel {{Veranstaltung}}',
            '{{#Challenge.Team}}Team {{Challenge.Team.Name}} ({{Challenge.Team.Nummer}})',
            'Ende',
        ], notesOn: 2);

        [$zip, $report] = $this->fill($template, ['Veranstaltung' => 'Regio'], [
            'Challenge.Team' => [
                ['Name' => 'Bots', 'Nummer' => '1'],
                ['Name' => 'Bricks', 'Nummer' => '2'],
                ['Name' => 'Bytes', 'Nummer' => '3'],
            ],
        ]);

        $this->assertSame(
            ['Titel Regio', 'Team Bots (1)', 'Team Bricks (2)', 'Team Bytes (3)', 'Ende'],
            $this->slideTexts($zip),
        );
        $this->assertSame(['#Challenge.Team'], array_values(array_filter($report['replaced'], fn ($k) => $k[0] === '#')));

        // Copies are declared, related and in the section right after the original.
        $types = (string) $zip->getFromName('[Content_Types].xml');
        $this->assertStringContainsString('PartName="/ppt/slides/slide4.xml"', $types);
        $this->assertStringContainsString('PartName="/ppt/slides/slide5.xml"', $types);
        $this->assertSame(['256', '257', '259', '260', '258'], $this->sectionIds($zip));

        // Notes stay with the original only.
        $this->assertStringContainsString('notesSlide', (string) $zip->getFromName('ppt/slides/_rels/slide2.xml.rels'));
        $this->assertStringNotContainsString('notesSlide', (string) $zip->getFromName('ppt/slides/_rels/slide4.xml.rels'));
        $zip->close();
    }

    #[Test]
    public function a_slide_per_group_repeats_the_paragraph_naming_members_per_member(): void
    {
        $template = $this->package(['{{#Challenge.Jury}}{{Challenge.Jury.Gruppe}}: {{Challenge.Jury.Name}}', 'Ende']);

        [$zip, $report] = $this->fill($template, [], [], [], [], [
            'Challenge.Jury' => [
                ['Gruppe' => 'Jury-Gruppe 1', 'Name' => ['Anna', 'Ben']],
                ['Gruppe' => 'Jury-Gruppe 2', 'Name' => ['Carla']],
            ],
        ]);

        $this->assertSame(
            ['Jury-Gruppe 1: AnnaJury-Gruppe 1: Ben', 'Jury-Gruppe 2: Carla', 'Ende'],
            $this->slideTexts($zip),
        );
        $this->assertSame([], $report['unknown']);
        $zip->close();
    }

    #[Test]
    public function placeholders_of_absent_programs_stay_empty_and_unreported(): void
    {
        $template = $this->package([
            '{{Veranstaltung}}: {{Explore.Zeit.Eröffnung}}{{Challenge.Zeit.Eröffnung}}',
            '{{#Explore.Team}}{{Explore.Team.Name}}',
            '{{?Explore.Logo}}Logo',
            '{{Exploer.Name}}',
        ]);

        [$zip, $report] = $this->fill($template, ['Veranstaltung' => 'Regio', 'Challenge.Zeit.Eröffnung' => '09:00'], absent: ['Explore']);

        $this->assertSame(['Regio: 09:00', '{{Exploer.Name}}'], $this->slideTexts($zip));
        $this->assertSame(['Exploer.Name'], $report['unknown'], 'Typos are still reported.');
        $zip->close();
    }

    #[Test]
    public function conditions_keep_or_drop_slides_and_dropped_slides_leave_no_trace(): void
    {
        $template = $this->package([
            '{{?Explore}}Nur mit Explore',
            '{{?!Explore}}Ohne Explore',
            '{{?Logos}}Mit Logos',
            '{{?WLAN.Name}}WLAN {{WLAN.Name}}',
            '{{?Gibtsnicht}}Unbekannt bleibt',
        ], notesOn: 1);

        [$zip, $report] = $this->fill(
            $template,
            ['WLAN.Name' => ''],
            [],
            ['Logos' => ['x']],
            ['Explore' => false],
        );

        $this->assertSame(['Ohne Explore', 'Mit Logos', 'Unbekannt bleibt'], $this->slideTexts($zip));
        $this->assertSame(['?Gibtsnicht'], $report['unknown']);

        $this->assertFalse($zip->locateName('ppt/slides/slide1.xml'));
        $this->assertFalse($zip->locateName('ppt/slides/_rels/slide1.xml.rels'));
        $this->assertFalse($zip->locateName('ppt/notesSlides/notesSlide1.xml'));
        $types = (string) $zip->getFromName('[Content_Types].xml');
        $this->assertStringNotContainsString('/ppt/slides/slide1.xml', $types);
        $this->assertStringNotContainsString('/ppt/notesSlides/notesSlide1.xml', $types);
        $this->assertStringNotContainsString('Target="slides/slide1.xml"', (string) $zip->getFromName('ppt/_rels/presentation.xml.rels'));
        $this->assertSame(['257', '258', '260'], $this->sectionIds($zip));
        $zip->close();
    }

    #[Test]
    public function hidden_slides_are_left_out(): void
    {
        $template = $this->package(['Titel {{Veranstaltung}}', 'Versteckt {{Tippfehler}}', 'Ende']);
        $zip = new ZipArchive;
        $zip->open($template);
        $zip->addFromString('ppt/slides/slide2.xml', str_replace('<p:sld ', '<p:sld show="0" ', (string) $zip->getFromName('ppt/slides/slide2.xml')));
        $zip->close();

        [$zip, $report] = $this->fill($template, ['Veranstaltung' => 'Regio']);

        $this->assertSame(['Titel Regio', 'Ende'], $this->slideTexts($zip));
        $this->assertSame([], $report['unknown'], 'Placeholders on hidden slides are not reported.');
        $zip->close();
    }

    #[Test]
    public function conditions_compare_numbers(): void
    {
        $template = $this->package([
            '{{?Challenge.Teams.Anzahl<10}}klein',
            '{{? Challenge.Teams.Anzahl > 8 }}{{?Challenge.Teams.Anzahl<17}}mittel',
            '{{?!Challenge.Teams.Anzahl<10}}groß',
            '{{?Challenge.Teams.Anzahl=12}}genau',
            '{{?Explore.Teams.Anzahl=0}}ohne Explore',
            '{{?Explore.Teams.Anzahl>0}}mit Explore',
            '{{?Veranstaltung<3}}Text',
        ]);

        [$zip, $report] = $this->fill($template, ['Challenge.Teams.Anzahl' => '12', 'Veranstaltung' => 'Regio'], absent: ['Explore']);

        $this->assertSame(['mittel', 'groß', 'genau', 'ohne Explore', 'Text'], $this->slideTexts($zip));
        $this->assertSame(['?Veranstaltung<3'], $report['unknown'], 'A value that is no number cannot be compared.');
        $zip->close();
    }

    #[Test]
    public function an_empty_list_drops_its_slide_and_an_unknown_list_keeps_it(): void
    {
        $template = $this->package(['{{#Helfer}}{{Helfer.Name}}', '{{#Gibtsnicht}}bleibt']);

        [$zip, $report] = $this->fill($template, [], ['Helfer' => []]);

        $this->assertSame(['bleibt'], $this->slideTexts($zip));
        $this->assertSame(['#Gibtsnicht'], $report['unknown']);
        $zip->close();
    }

    /**
     * @return array{0: ZipArchive, 1: array{replaced: list<string>, unknown: list<string>}}
     */
    private function fill(string $template, array $values, array $lists = [], array $images = [], array $conditions = [], array $groups = [], array $absent = []): array
    {
        $target = $this->tmp();
        $report = (new PptxTemplateFiller)->fill($template, $target, $values, $lists, $images, $conditions, $groups, $absent);
        $zip = new ZipArchive;
        $zip->open($target);

        return [$zip, $report];
    }

    /** @return list<string> slide texts in show order */
    private function slideTexts(ZipArchive $zip): array
    {
        $presentation = (string) $zip->getFromName('ppt/presentation.xml');
        $rels = (string) $zip->getFromName('ppt/_rels/presentation.xml.rels');
        preg_match_all('/<p:sldId id="\d+" r:id="([^"]+)"\/>/', $presentation, $ids);
        $texts = [];
        foreach ($ids[1] as $rid) {
            preg_match('/Id="'.preg_quote($rid, '/').'"[^>]*Target="([^"]+)"/', $rels, $target);
            preg_match_all('#<a:t>(.*?)</a:t>#', (string) $zip->getFromName('ppt/'.$target[1]), $t);
            $texts[] = implode('', $t[1]);
        }

        return $texts;
    }

    /** @return list<string> */
    private function sectionIds(ZipArchive $zip): array
    {
        preg_match_all('/<p14:sldId id="(\d+)"\/>/', (string) $zip->getFromName('ppt/presentation.xml'), $m);

        return $m[1];
    }

    /**
     * A small but complete package: one paragraph per slide, slide ids from 256, all in one section.
     *
     * @param  list<string>  $slideTexts
     */
    private function package(array $slideTexts, ?int $notesOn = null): string
    {
        $path = $this->tmp();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $overrides = '';
        $presRels = '';
        $sldIds = '';
        $sectionIds = '';
        foreach ($slideTexts as $index => $text) {
            $n = $index + 1;
            $zip->addFromString("ppt/slides/slide{$n}.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
                .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
                .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
                .'<p:cSld><p:spTree><p:sp><p:txBody><a:bodyPr/><a:p><a:r><a:t>'.htmlspecialchars($text, ENT_XML1).'</a:t></a:r></a:p>'
                .'</p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
            $slideRels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>';
            if ($notesOn === $n) {
                $slideRels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide" Target="../notesSlides/notesSlide1.xml"/>';
                $zip->addFromString('ppt/notesSlides/notesSlide1.xml', '<p:notes xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>');
                $zip->addFromString('ppt/notesSlides/_rels/notesSlide1.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
                $overrides .= '<Override PartName="/ppt/notesSlides/notesSlide1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.notesSlide+xml"/>';
            }
            $zip->addFromString("ppt/slides/_rels/slide{$n}.xml.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$slideRels.'</Relationships>');
            $overrides .= '<Override PartName="/ppt/slides/slide'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
            $presRels .= '<Relationship Id="rId'.($n + 10).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide'.$n.'.xml"/>';
            $sldIds .= '<p:sldId id="'.(255 + $n).'" r:id="rId'.($n + 10).'"/>';
            $sectionIds .= '<p14:sldId id="'.(255 + $n).'"/>';
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/>'.$overrides.'</Types>');
        $zip->addFromString('ppt/presentation.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            .'<p:sldIdLst>'.$sldIds.'</p:sldIdLst><p:sldSz cx="9144000" cy="5143500"/>'
            .'<p:extLst><p:ext uri="{521415D9-36F7-43E2-AB2F-B90AF26B5E84}">'
            .'<p14:sectionLst xmlns:p14="http://schemas.microsoft.com/office/powerpoint/2010/main">'
            .'<p14:section name="Alles" id="{00000000-0000-0000-0000-000000000001}"><p14:sldIdLst>'.$sectionIds.'</p14:sldIdLst></p14:section>'
            .'</p14:sectionLst></p:ext></p:extLst></p:presentation>');
        $zip->addFromString('ppt/_rels/presentation.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$presRels.'</Relationships>');
        $zip->close();

        return $path;
    }

    private function tmp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx-slides');
        $this->files[] = $path;

        return $path;
    }
}
