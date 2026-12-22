<?php

namespace App\Pptx;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Fills {{placeholders}} in a PowerPoint template.
 *
 * A .pptx is a zip of XML parts. PowerPoint often splits one typed placeholder over
 * several text runs (spell check, autocorrect, partial formatting), so a paragraph's
 * runs are read as one string, matched there and written back: the replacement goes
 * into the run where the placeholder starts and keeps that run's formatting.
 */
final class PptxTemplateFiller
{
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const PLACEHOLDER = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /** Slides, plus layouts and masters so a footer typed there is filled too. */
    private const PART_PATTERN = '#^ppt/(slides|slideLayouts|slideMasters)/[^/]+\.xml$#';

    /**
     * @param  array<string, string>  $values  placeholder key => text
     * @return array{replaced: list<string>, unknown: list<string>}
     */
    public function fill(string $templatePath, string $targetPath, array $values): array
    {
        if (! copy($templatePath, $targetPath)) {
            throw new RuntimeException('Vorlage konnte nicht kopiert werden.');
        }

        $zip = new ZipArchive;
        if ($zip->open($targetPath) !== true || $zip->locateName('ppt/presentation.xml') === false) {
            throw new RuntimeException('Die Datei ist keine PowerPoint-Präsentation (.pptx).');
        }

        $lookup = [];
        foreach ($values as $key => $value) {
            $lookup[self::normalize((string) $key)] = (string) $value;
        }

        $replaced = [];
        $unknown = [];

        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match(self::PART_PATTERN, $name)) {
                $parts[] = $name;
            }
        }

        foreach ($parts as $name) {
            $xml = $zip->getFromName($name);
            // Split runs may keep "{{" apart in the raw XML, so a single brace is enough to look.
            if ($xml === false || ! str_contains($xml, '{')) {
                continue;
            }

            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                continue;
            }

            if ($this->fillDocument($doc, $lookup, $replaced, $unknown)) {
                $zip->addFromString($name, (string) $doc->saveXML());
            }
        }

        $zip->close();

        return [
            'replaced' => array_values(array_unique($replaced)),
            'unknown' => array_values(array_unique($unknown)),
        ];
    }

    /**
     * Placeholder keys a template uses, in order of first appearance.
     *
     * @return list<string>
     */
    public function placeholdersIn(string $templatePath): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pptx');
        try {
            $result = $this->fill($templatePath, $tmp, []);
        } finally {
            @unlink($tmp);
        }

        return $result['unknown'];
    }

    /**
     * @param  array<string, string>  $lookup
     * @param  list<string>  $replaced
     * @param  list<string>  $unknown
     */
    private function fillDocument(DOMDocument $doc, array $lookup, array &$replaced, array &$unknown): bool
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('a', self::NS_A);

        $changed = false;
        foreach ($xpath->query('//a:p') as $paragraph) {
            /** @var list<DOMElement> $texts */
            $texts = [];
            foreach ($xpath->query('./a:r/a:t', $paragraph) as $t) {
                $texts[] = $t;
            }
            if ($texts === []) {
                continue;
            }

            $runs = array_map(fn (DOMElement $t) => $t->textContent, $texts);
            $joined = implode('', $runs);
            if (! str_contains($joined, '{{')) {
                continue;
            }

            preg_match_all(self::PLACEHOLDER, $joined, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
            if ($matches === []) {
                continue;
            }

            // Back to front, so earlier offsets stay valid.
            foreach (array_reverse($matches) as $match) {
                $key = trim($match[1][0]);
                $normalized = self::normalize($key);
                if (! array_key_exists($normalized, $lookup)) {
                    $unknown[] = $key;

                    continue;
                }

                $start = mb_strlen(substr($joined, 0, $match[0][1]));
                $length = mb_strlen($match[0][0]);
                $runs = $this->replaceRange($runs, $start, $length, $lookup[$normalized]);
                $replaced[] = $key;
                $changed = true;
            }

            foreach ($texts as $index => $t) {
                if ($t->textContent !== $runs[$index]) {
                    $t->textContent = $runs[$index];
                }
            }
        }

        return $changed;
    }

    /**
     * Replace the characters [start, start+length) of the joined runs. The new text
     * goes into the run holding the first character; later runs lose their share.
     *
     * @param  list<string>  $runs
     * @return list<string>
     */
    private function replaceRange(array $runs, int $start, int $length, string $replacement): array
    {
        $end = $start + $length;
        $offset = 0;
        $placed = false;

        foreach ($runs as $index => $text) {
            $runLength = mb_strlen($text);
            $runStart = $offset;
            $runEnd = $offset + $runLength;
            $offset = $runEnd;

            if ($runEnd <= $start || $runStart >= $end) {
                continue;
            }

            $cutFrom = max($start, $runStart) - $runStart;
            $cutTo = min($end, $runEnd) - $runStart;
            $before = mb_substr($text, 0, $cutFrom);
            $after = mb_substr($text, $cutTo);

            $runs[$index] = $before.($placed ? '' : $replacement).$after;
            $placed = true;
        }

        return $runs;
    }

    /** Keys match regardless of case and spaces, e.g. "challenge.zeit.eröffnung". */
    public static function normalize(string $key): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', $key) ?? $key);
    }
}
