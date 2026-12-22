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
    private function fill(string $template, array $values, array $lists = []): array
    {
        $target = $this->tmp();
        $report = (new PptxTemplateFiller)->fill($template, $target, $values, $lists);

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

    private function tmp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx-test');
        $this->files[] = $path;

        return $path;
    }
}
