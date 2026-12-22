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
 *
 * Lists: a table row holding {{Team.Name}} is repeated once per team. Outside tables
 * the paragraph is repeated, which turns a bullet into a bullet list.
 */
final class PptxTemplateFiller
{
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const PLACEHOLDER = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /** Slides, plus layouts and masters so a footer typed there is filled too. */
    private const PART_PATTERN = '#^ppt/(slides|slideLayouts|slideMasters)/[^/]+\.xml$#';

    /** @var array<string, string> normalized key => text */
    private array $values = [];

    /** @var array<string, list<array<string, string>>> normalized prefix => items (normalized field => text) */
    private array $lists = [];

    /** @var list<string> */
    private array $replaced = [];

    /** @var list<string> */
    private array $unknown = [];

    /**
     * @param  array<string, string>  $values  placeholder key => text
     * @param  array<string, list<array<string, string>>>  $lists  list prefix (e.g. "Challenge.Team") => items (field => text)
     * @return array{replaced: list<string>, unknown: list<string>}
     */
    public function fill(string $templatePath, string $targetPath, array $values, array $lists = []): array
    {
        if (! copy($templatePath, $targetPath)) {
            throw new RuntimeException('Vorlage konnte nicht kopiert werden.');
        }

        $zip = new ZipArchive;
        if ($zip->open($targetPath) !== true || $zip->locateName('ppt/presentation.xml') === false) {
            throw new RuntimeException('Die Datei ist keine PowerPoint-Präsentation (.pptx).');
        }

        $this->values = [];
        foreach ($values as $key => $value) {
            $this->values[self::normalize((string) $key)] = (string) $value;
        }
        $this->lists = [];
        foreach ($lists as $prefix => $items) {
            $this->lists[self::normalize((string) $prefix)] = array_map(function (array $item) {
                $normalized = [];
                foreach ($item as $field => $value) {
                    $normalized[self::normalize((string) $field)] = (string) $value;
                }

                return $normalized;
            }, array_values($items));
        }
        $this->replaced = [];
        $this->unknown = [];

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

            if ($this->fillDocument($doc)) {
                $zip->addFromString($name, (string) $doc->saveXML());
            }
        }

        $zip->close();

        return [
            'replaced' => array_values(array_unique($this->replaced)),
            'unknown' => array_values(array_unique($this->unknown)),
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

    private function fillDocument(DOMDocument $doc): bool
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('a', self::NS_A);

        $changed = false;

        // Lists first: table rows, then paragraphs outside tables.
        foreach (iterator_to_array($xpath->query('//a:tr')) as $row) {
            $changed = $this->expand($xpath, $row) || $changed;
        }
        foreach (iterator_to_array($xpath->query('//a:p[not(ancestor::a:tbl)]')) as $paragraph) {
            $changed = $this->expand($xpath, $paragraph) || $changed;
        }

        $general = fn (string $key): ?string => $this->values[$key] ?? null;
        foreach ($xpath->query('//a:p') as $paragraph) {
            $changed = $this->fillParagraph($xpath, $paragraph, $general) || $changed;
        }

        return $changed;
    }

    /**
     * Repeat a row or paragraph once per item of the list its first list placeholder names.
     * An empty list leaves one copy with the list fields blank, so slides stay valid.
     */
    private function expand(DOMXPath $xpath, DOMElement $element): bool
    {
        $prefix = $this->listPrefixIn($xpath, $element);
        if ($prefix === null) {
            return false;
        }

        $items = $this->lists[$prefix] ?: [[]];
        $isEmpty = $this->lists[$prefix] === [];
        $parent = $element->parentNode;

        foreach ($items as $item) {
            $copy = $element->cloneNode(true);
            $parent->insertBefore($copy, $element);

            $resolve = function (string $key) use ($prefix, $item, $isEmpty): ?string {
                if (str_starts_with($key, $prefix.'.')) {
                    $field = substr($key, strlen($prefix) + 1);
                    if ($isEmpty) {
                        return '';
                    }

                    return $item[$field] ?? null;
                }

                return $this->values[$key] ?? null;
            };

            $paragraphs = $copy->localName === 'p' ? [$copy] : iterator_to_array($xpath->query('.//a:p', $copy));
            foreach ($paragraphs as $paragraph) {
                $this->fillParagraph($xpath, $paragraph, $resolve);
            }
        }

        $parent->removeChild($element);

        return true;
    }

    /** The longest list prefix used by the first list placeholder in the element, if any. */
    private function listPrefixIn(DOMXPath $xpath, DOMElement $element): ?string
    {
        if ($this->lists === []) {
            return null;
        }

        $paragraphs = $element->localName === 'p' ? [$element] : iterator_to_array($xpath->query('.//a:p', $element));
        foreach ($paragraphs as $paragraph) {
            $joined = '';
            foreach ($xpath->query('./a:r/a:t', $paragraph) as $t) {
                $joined .= $t->textContent;
            }
            if (! preg_match_all(self::PLACEHOLDER, $joined, $matches)) {
                continue;
            }
            foreach ($matches[1] as $key) {
                $key = self::normalize($key);
                $best = null;
                foreach (array_keys($this->lists) as $prefix) {
                    if (str_starts_with($key, $prefix.'.') && ($best === null || strlen($prefix) > strlen($best))) {
                        $best = $prefix;
                    }
                }
                if ($best !== null) {
                    return $best;
                }
            }
        }

        return null;
    }

    /**
     * @param  callable(string): ?string  $resolve  normalized key => text, null when unknown
     */
    private function fillParagraph(DOMXPath $xpath, DOMElement $paragraph, callable $resolve): bool
    {
        /** @var list<DOMElement> $texts */
        $texts = [];
        foreach ($xpath->query('./a:r/a:t', $paragraph) as $t) {
            $texts[] = $t;
        }
        if ($texts === []) {
            return false;
        }

        $runs = array_map(fn (DOMElement $t) => $t->textContent, $texts);
        $joined = implode('', $runs);
        if (! str_contains($joined, '{{')) {
            return false;
        }

        preg_match_all(self::PLACEHOLDER, $joined, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $changed = false;

        // Back to front, so earlier offsets stay valid.
        foreach (array_reverse($matches) as $match) {
            $key = trim($match[1][0]);
            $value = $resolve(self::normalize($key));
            if ($value === null) {
                $this->unknown[] = $key;

                continue;
            }

            $start = mb_strlen(substr($joined, 0, $match[0][1]));
            $length = mb_strlen($match[0][0]);
            $runs = $this->replaceRange($runs, $start, $length, $value);
            $this->replaced[] = $key;
            $changed = true;
        }

        foreach ($texts as $index => $t) {
            if ($t->textContent !== $runs[$index]) {
                $t->textContent = $runs[$index];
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
