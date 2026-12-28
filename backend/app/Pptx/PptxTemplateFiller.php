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
 *
 * Slides: {{#Team}} on a slide repeats it once per team, list fields like {{Team.Name}}
 * then take that team's values. {{?Explore}} keeps a slide only when the condition holds,
 * {{?!Explore}} only when it does not.
 *
 * Images: a picture whose alt text holds {{Logos}} is swapped for the image(s), each
 * fitted into the picture's frame without distortion. Several images share the frame
 * side by side.
 */
final class PptxTemplateFiller
{
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const REL_IMAGE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';

    private const NS_CT = 'http://schemas.openxmlformats.org/package/2006/content-types';

    private const NS_DGM = 'http://schemas.openxmlformats.org/drawingml/2006/diagram';

    private const REL_DIAGRAM_DATA = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/diagramData';

    private const REL_DIAGRAM_DRAWING = 'http://schemas.microsoft.com/office/2007/relationships/diagramDrawing';

    /** getimagesize type => [extension, content type] */
    private const IMAGE_TYPES = [
        IMAGETYPE_PNG => ['png', 'image/png'],
        IMAGETYPE_JPEG => ['jpeg', 'image/jpeg'],
        IMAGETYPE_GIF => ['gif', 'image/gif'],
    ];

    private const PLACEHOLDER = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /** Slide markers: {{#List}} repeats, {{?Condition}} / {{?!Condition}} keeps or drops. */
    private const MARKER = '/^[#?]/u';

    /** Slides, plus layouts and masters so a footer typed there is filled too. */
    private const PART_PATTERN = '#^ppt/(slides|slideLayouts|slideMasters)/[^/]+\.xml$#';

    /** @var array<string, string> normalized key => text */
    private array $values = [];

    /**
     * Normalized prefix => items (normalized field => text). Items of group lists also hold
     * a list of texts for their members.
     *
     * @var array<string, list<array<string, string|list<string>>>>
     */
    private array $lists = [];

    /** @var array<string, true> prefixes of group lists, which repeat a table column */
    private array $columnLists = [];

    /** @var list<string> normalized prefixes whose unknown placeholders stay silently empty */
    private array $absent = [];

    /** @var array<string, bool> normalized condition => holds */
    private array $conditions = [];

    /** @var array<string, array{prefix: string, item: array<string, string>}> slide part => list entry it shows */
    private array $slideContexts = [];

    /** @var array{prefix: string, item: array<string, string>}|null entry of the slide being filled */
    private ?array $slideContext = null;

    /** @var array<string, list<string>> normalized key => image bytes */
    private array $images = [];

    /** @var array<string, string> sha1 => media part name, so one image is stored once */
    private array $media = [];

    /** @var array<string, true> extensions the package must declare */
    private array $extensions = [];

    private ?ZipArchive $zip = null;

    /** @var list<string> */
    private array $replaced = [];

    /** @var list<string> */
    private array $unknown = [];

    /**
     * @param  array<string, string>  $values  placeholder key => text
     * @param  array<string, list<array<string, string>>>  $lists  list prefix (e.g. "Challenge.Team") => items (field => text)
     * @param  array<string, list<string>>  $images  image key => image file contents (PNG, JPEG or GIF)
     * @param  array<string, bool>  $conditions  condition => holds, for {{?Condition}}
     * @param  array<string, list<array<string, string|list<string>>>>  $groups  group list prefix (e.g. "Challenge.Jury")
     *                                                                           => groups (field => text, or texts per member)
     * @param  list<string>  $absent  prefixes (e.g. "Explore") of programs the event lacks: their
     *                                placeholders become empty, their slides and pictures go, unreported
     * @return array{replaced: list<string>, unknown: list<string>}
     */
    public function fill(
        string $templatePath,
        string $targetPath,
        array $values,
        array $lists = [],
        array $images = [],
        array $conditions = [],
        array $groups = [],
        array $absent = [],
    ): array {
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
        $this->columnLists = [];
        $normalizeItems = fn (array $items) => array_map(function (array $item) {
            $normalized = [];
            foreach ($item as $field => $value) {
                $normalized[self::normalize((string) $field)] = is_array($value)
                    ? array_map('strval', array_values($value))
                    : (string) $value;
            }

            return $normalized;
        }, array_values($items));
        foreach ($lists as $prefix => $items) {
            $this->lists[self::normalize((string) $prefix)] = $normalizeItems($items);
        }
        foreach ($groups as $prefix => $items) {
            $key = self::normalize((string) $prefix);
            $this->lists[$key] = $normalizeItems($items);
            $this->columnLists[$key] = true;
        }
        $this->images = [];
        foreach ($images as $key => $files) {
            $this->images[self::normalize((string) $key)] = array_values($files);
        }
        $this->conditions = [];
        foreach ($conditions as $key => $holds) {
            $this->conditions[self::normalize((string) $key)] = (bool) $holds;
        }
        $this->absent = array_map(fn ($prefix) => self::normalize((string) $prefix), array_values($absent));
        $this->media = [];
        $this->extensions = [];
        $this->zip = $zip;
        $this->replaced = [];
        $this->unknown = [];
        $this->slideContexts = [];

        $this->restructureSlides($zip);
        $this->fillDiagrams($zip);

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

            $this->slideContext = $this->slideContexts[$name] ?? null;
            $changed = $this->fillImages($doc, $name);
            if ($this->fillDocument($doc) || $changed) {
                $zip->addFromString($name, (string) $doc->saveXML());
            }
        }
        $this->slideContext = null;

        $this->declareExtensions($zip);
        $zip->close();
        $this->zip = null;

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

    /** Event values, plus the list entry of the slide being filled. */
    private function general(string $key): ?string
    {
        $context = $this->slideContext;
        if ($context !== null && str_starts_with($key, $context['prefix'].'.')) {
            return self::text($context['item'][substr($key, strlen($context['prefix']) + 1)] ?? null);
        }

        return $this->values[$key] ?? null;
    }

    /**
     * Apply slide markers: drop hidden slides and slides whose condition fails, repeat slides per list entry.
     * Copies are made first and removals last, so part names are never reused.
     */
    private function restructureSlides(ZipArchive $zip): void
    {
        if ($zip->locateName('ppt/_rels/presentation.xml.rels') === false) {
            return;
        }

        $slides = new PptxSlides($zip);
        $remove = [];
        $changed = false;

        foreach ($slides->ordered() as $part) {
            $xml = (string) $zip->getFromName($part);
            // Hidden slides in the template are notes for its authors, not part of the result.
            if (preg_match('/<p:sld\b[^>]*\bshow="(0|false)"/', $xml)) {
                $remove[] = $part;
                $changed = true;

                continue;
            }
            $markers = $this->markersIn($xml);
            if ($markers === []) {
                continue;
            }

            $keep = true;
            $repeat = null;
            foreach ($markers as $marker) {
                $name = trim(mb_substr($marker, 1));
                if ($marker[0] === '?') {
                    $negate = str_starts_with($name, '!');
                    $holds = $this->comparison(self::normalize(ltrim($name, '!')))
                        ?? $this->condition(self::normalize(ltrim($name, '!')));
                    if ($holds === null && $this->isAbsent(self::normalize(ltrim($name, '!')))) {
                        $holds = false;
                    }
                    if ($holds === null) {
                        $this->unknown[] = $marker;

                        continue;
                    }
                    $this->replaced[] = $marker;
                    $keep = $keep && ($negate ? ! $holds : $holds);
                } elseif ($repeat === null) {
                    $prefix = self::normalize($name);
                    if (! array_key_exists($prefix, $this->lists) && $this->isAbsent($prefix)) {
                        $keep = false;

                        continue;
                    }
                    if (! array_key_exists($prefix, $this->lists)) {
                        $this->unknown[] = $marker;

                        continue;
                    }
                    $this->replaced[] = $marker;
                    $repeat = $prefix;
                }
            }

            if (! $keep || ($repeat !== null && $this->lists[$repeat] === [])) {
                $remove[] = $part;
                $changed = true;

                continue;
            }
            if ($repeat === null) {
                continue;
            }

            $items = $this->lists[$repeat];
            $this->slideContexts[$part] = ['prefix' => $repeat, 'item' => $items[0]];
            $last = $part;
            foreach (array_slice($items, 1) as $item) {
                $last = $slides->copyAfter($part, $last);
                $this->slideContexts[$last] = ['prefix' => $repeat, 'item' => $item];
                $changed = true;
            }
        }

        foreach ($remove as $part) {
            $slides->remove($part);
        }
        if ($changed) {
            $slides->save();
        }
    }

    /**
     * SmartArt: the entry whose text holds a list placeholder is repeated per item, with its
     * sub-points. PowerPoint lays the SmartArt out again on opening, because the stored
     * drawing and the presentation points are dropped; so the boxes scale with the count.
     * Other placeholders in SmartArt text are filled as usual.
     */
    private function fillDiagrams(ZipArchive $zip): void
    {
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^ppt/diagrams/data\d+\.xml$#', $name)) {
                $parts[] = $name;
            }
        }

        foreach ($parts as $part) {
            $xml = $zip->getFromName($part);
            if ($xml === false || ! str_contains($xml, '{')) {
                continue;
            }
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                continue;
            }
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('a', self::NS_A);
            $xpath->registerNamespace('dgm', self::NS_DGM);

            $map = $this->repeatDiagramEntry($xpath);
            $repeated = $map !== null;
            if ($repeated) {
                $this->repeatDiagramAnimations($zip, $part, $map);
            }

            $general = fn (string $key): ?string => $this->general($key);
            $filled = false;
            foreach ($xpath->query('//dgm:pt/dgm:t/a:p') as $paragraph) {
                $filled = $this->fillParagraph($xpath, $paragraph, $general) || $filled;
            }
            $filled = $this->applyInlineFormatting($xpath) || $filled;

            if ($repeated || $filled) {
                $this->dropDiagramDrawing($zip, $xpath, $part);
                $zip->addFromString($part, (string) $doc->saveXML());
            }
        }
    }

    /**
     * Repeat the SmartArt entry holding a list placeholder: its points, the transitions
     * between them and their presentation points, with fresh ids, filled per item.
     *
     * @return array<string, list<string>>|null old point id => the new ids, one per item
     */
    private function repeatDiagramEntry(DOMXPath $xpath): ?array
    {
        $root = $xpath->query('//dgm:ptLst/dgm:pt[@type="doc"]')->item(0);
        if (! $root instanceof DOMElement || $this->lists === []) {
            return null;
        }

        $points = [];
        foreach ($xpath->query('//dgm:ptLst/dgm:pt') as $point) {
            $points[$point->getAttribute('modelId')] = $point;
        }
        $parentOf = [];
        $childCxns = [];
        foreach ($xpath->query('//dgm:cxnLst/dgm:cxn[not(@type) or @type="parOf"]') as $cxn) {
            $parentOf[$cxn->getAttribute('destId')] = $cxn->getAttribute('srcId');
            $childCxns[$cxn->getAttribute('srcId')][] = $cxn;
        }

        $rootId = $root->getAttribute('modelId');
        $entryId = null;
        $prefix = null;
        foreach ($points as $id => $point) {
            $type = $point->getAttribute('type');
            if (($type !== '' && $type !== 'node') || $id === $rootId) {
                continue;
            }
            $found = $this->listPrefixIn($xpath, $point);
            if ($found === null) {
                continue;
            }
            $top = $id;
            while (isset($parentOf[$top]) && $parentOf[$top] !== $rootId) {
                $top = $parentOf[$top];
            }
            if (($parentOf[$top] ?? null) === $rootId) {
                $entryId = $top;
                $prefix = $found;
                break;
            }
        }
        if ($entryId === null) {
            return null;
        }

        // Data points of the entry: the entry, its descendants and their transitions.
        $subtree = [$entryId];
        $groupCxns = [];
        foreach ($childCxns[$rootId] ?? [] as $cxn) {
            if ($cxn->getAttribute('destId') === $entryId) {
                $groupCxns[] = $cxn;
            }
        }
        for ($i = 0; $i < count($subtree); $i++) {
            foreach ($childCxns[$subtree[$i]] ?? [] as $cxn) {
                $groupCxns[] = $cxn;
                $subtree[] = $cxn->getAttribute('destId');
            }
        }
        $dataIds = $subtree;
        foreach ($groupCxns as $cxn) {
            foreach (['parTransId', 'sibTransId'] as $attr) {
                if (isset($points[$cxn->getAttribute($attr)])) {
                    $dataIds[] = $cxn->getAttribute($attr);
                }
            }
        }

        // Their presentation points, which the layout draws and animations point at.
        $presIds = [];
        foreach ($points as $id => $point) {
            if ($point->getAttribute('type') !== 'pres') {
                continue;
            }
            $prSet = $xpath->query('./dgm:prSet', $point)->item(0);
            if ($prSet instanceof DOMElement && in_array($prSet->getAttribute('presAssocID'), $dataIds, true)) {
                $presIds[] = $id;
            }
        }
        $ownIds = array_flip(array_merge($dataIds, $presIds));
        foreach ($xpath->query('//dgm:cxnLst/dgm:cxn[@type="presOf" or @type="presParOf"]') as $cxn) {
            if (isset($ownIds[$cxn->getAttribute('destId')]) || ($cxn->getAttribute('type') === 'presOf' && isset($ownIds[$cxn->getAttribute('srcId')]))) {
                $groupCxns[] = $cxn;
            }
        }
        $groupPoints = array_values(array_filter(array_map(fn ($id) => $points[$id] ?? null, array_keys($ownIds))));

        $items = $this->lists[$prefix] ?: [[]];
        $isEmpty = $this->lists[$prefix] === [];
        $count = count($items);
        $anchorPoint = $points[$entryId];
        $anchorCxn = $groupCxns[0];
        $map = [];
        foreach ($items as $index => $item) {
            $ids = [];
            foreach (array_keys($ownIds) as $old) {
                $ids[$old] = self::guid();
                $map[$old][] = $ids[$old];
            }
            $newPoints = [];
            foreach ($groupPoints as $point) {
                $copy = $point->cloneNode(true);
                $copy->setAttribute('modelId', $ids[$point->getAttribute('modelId')]);
                if ($copy->hasAttribute('cxnId')) {
                    $copy->setAttribute('cxnId', '');
                }
                $prSet = $xpath->query('./dgm:prSet', $copy)->item(0);
                if ($prSet instanceof DOMElement && $copy->getAttribute('type') === 'pres') {
                    $assoc = $prSet->getAttribute('presAssocID');
                    if (isset($ids[$assoc])) {
                        $prSet->setAttribute('presAssocID', $ids[$assoc]);
                    }
                    if ((int) $prSet->getAttribute('presStyleCnt') > 0) {
                        $prSet->setAttribute('presStyleIdx', (string) $index);
                        $prSet->setAttribute('presStyleCnt', (string) $count);
                    }
                }
                $anchorPoint->parentNode->insertBefore($copy, $anchorPoint);
                $type = $copy->getAttribute('type');
                if ($type === '' || $type === 'node') {
                    $this->fillWithItem($xpath, iterator_to_array($xpath->query('./dgm:t/a:p', $copy)), $prefix, $item, $isEmpty, false);
                }
                $newPoints[$copy->getAttribute('modelId')] = $copy;
            }
            foreach ($groupCxns as $cxn) {
                $copy = $cxn->cloneNode(true);
                $cxnId = self::guid();
                $copy->setAttribute('modelId', $cxnId);
                foreach (['srcId', 'destId', 'parTransId', 'sibTransId'] as $attr) {
                    $value = $copy->getAttribute($attr);
                    if (! isset($ids[$value])) {
                        continue;
                    }
                    $copy->setAttribute($attr, $ids[$value]);
                    if ($attr === 'parTransId' || $attr === 'sibTransId') {
                        $newPoints[$ids[$value]]->setAttribute('cxnId', $cxnId);
                    }
                }
                $anchorCxn->parentNode->insertBefore($copy, $anchorCxn);
            }
        }

        foreach ($groupPoints as $point) {
            $point->parentNode->removeChild($point);
        }
        foreach ($groupCxns as $cxn) {
            $cxn->parentNode->removeChild($cxn);
        }

        // Children in their new order, below the root and below outer presentation points.
        $orders = [];
        foreach ($xpath->query('//dgm:cxnLst/dgm:cxn[not(@type) or @type="parOf" or @type="presParOf"]') as $cxn) {
            $key = $cxn->getAttribute('type').'|'.$cxn->getAttribute('srcId');
            $cxn->setAttribute('srcOrd', (string) ($orders[$key] = ($orders[$key] ?? -1) + 1));
        }

        return $map;
    }

    /**
     * Repeat animation steps aimed at a repeated SmartArt point, one per copy, so an
     * "one by one" build shows each team on its own click.
     *
     * @param  array<string, list<string>>  $map  old point id => new ids
     */
    private function repeatDiagramAnimations(ZipArchive $zip, string $dataPart, array $map): void
    {
        foreach ($this->slidesUsing($zip, $dataPart) as $slidePart) {
            $xml = (string) $zip->getFromName($slidePart);
            if (! str_contains($xml, '<p:timing')) {
                continue;
            }
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                continue;
            }
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('a', self::NS_A);
            $xpath->registerNamespace('p', self::NS_P);

            $nextId = 0;
            foreach ($xpath->query('//p:timing//p:cTn[@id]') as $ctn) {
                $nextId = max($nextId, (int) $ctn->getAttribute('id'));
            }

            $changed = false;
            foreach (iterator_to_array($xpath->query('//p:timing//a:dgm[@id]')) as $target) {
                $old = $target->getAttribute('id');
                if (! isset($map[$old]) || ! $target->parentNode) {
                    continue;
                }
                // The click step, or the effect itself if the click holds other targets too.
                $effect = $xpath->query('ancestor::p:par[p:cTn[@presetClass]][1]', $target)->item(0);
                $click = $xpath->query('ancestor::p:par[parent::p:childTnLst/parent::p:cTn[@nodeType="mainSeq"]][1]', $target)->item(0);
                $step = $click instanceof DOMElement && $xpath->query('.//a:dgm[@id!="'.$old.'"]', $click)->length === 0 ? $click : $effect;
                if (! $step instanceof DOMElement) {
                    continue;
                }
                foreach ($map[$old] as $new) {
                    $copy = $step->cloneNode(true);
                    foreach ($xpath->query('.//a:dgm[@id="'.$old.'"]', $copy) as $dgm) {
                        $dgm->setAttribute('id', $new);
                    }
                    foreach ($xpath->query('descendant-or-self::p:cTn[@id]', $copy) as $ctn) {
                        $ctn->setAttribute('id', (string) ++$nextId);
                    }
                    $step->parentNode->insertBefore($copy, $step);
                }
                $step->parentNode->removeChild($step);
                $changed = true;
            }

            if ($changed) {
                $zip->addFromString($slidePart, (string) $doc->saveXML());
            }
        }
    }

    /** @return list<string> slide parts whose SmartArt uses the data part */
    private function slidesUsing(ZipArchive $zip, string $dataPart): array
    {
        $slides = [];
        $target = '../diagrams/'.basename($dataPart);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $relsName = (string) $zip->getNameIndex($i);
            if (preg_match('#^ppt/slides/_rels/([^/]+)\.rels$#', $relsName, $m)
                && str_contains((string) $zip->getFromName($relsName), 'Target="'.$target.'"')) {
                $slides[] = 'ppt/slides/'.$m[1];
            }
        }

        return $slides;
    }

    /** Drop the stored SmartArt drawing, so PowerPoint draws the changed data anew. */
    private function dropDiagramDrawing(ZipArchive $zip, DOMXPath $xpath, string $dataPart): void
    {
        $ext = null;
        foreach ($xpath->query('//dgm:extLst/a:ext[@uri="http://schemas.microsoft.com/office/drawing/2008/diagram"]') as $candidate) {
            $ext = $candidate;
        }
        $relId = $ext instanceof DOMElement ? $ext->firstElementChild?->getAttribute('relId') : null;
        if ($ext instanceof DOMElement) {
            $list = $ext->parentNode;
            $list->removeChild($ext);
            if ($list instanceof DOMElement && $list->childElementCount === 0) {
                $list->parentNode->removeChild($list);
            }
        }
        if (! $relId) {
            return;
        }

        $target = '../diagrams/'.basename($dataPart);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $relsName = (string) $zip->getNameIndex($i);
            if (! preg_match('#^ppt/slides/_rels/[^/]+\.rels$#', $relsName)) {
                continue;
            }
            $rels = new DOMDocument;
            if (! $rels->loadXML((string) $zip->getFromName($relsName))) {
                continue;
            }
            $usesData = false;
            $drawing = null;
            foreach ($rels->getElementsByTagNameNS(self::NS_REL, 'Relationship') as $rel) {
                if ($rel->getAttribute('Type') === self::REL_DIAGRAM_DATA && $rel->getAttribute('Target') === $target) {
                    $usesData = true;
                }
                if ($rel->getAttribute('Type') === self::REL_DIAGRAM_DRAWING && $rel->getAttribute('Id') === $relId) {
                    $drawing = $rel;
                }
            }
            if (! $usesData || $drawing === null) {
                continue;
            }

            $drawingPart = 'ppt/diagrams/'.basename($drawing->getAttribute('Target'));
            $drawing->parentNode->removeChild($drawing);
            $zip->addFromString($relsName, (string) $rels->saveXML());

            $stillUsed = false;
            for ($j = 0; $j < $zip->numFiles; $j++) {
                $other = (string) $zip->getNameIndex($j);
                if ($other !== $relsName && str_ends_with($other, '.rels')
                    && str_contains((string) $zip->getFromName($other), '/'.basename($drawingPart).'"')) {
                    $stillUsed = true;
                }
            }
            if (! $stillUsed) {
                $zip->deleteName($drawingPart);
                $zip->deleteName('ppt/diagrams/_rels/'.basename($drawingPart).'.rels');
                $types = (string) $zip->getFromName('[Content_Types].xml');
                $types = (string) preg_replace('#<Override PartName="/'.preg_quote($drawingPart, '#').'"[^>]*/>#', '', $types);
                $zip->addFromString('[Content_Types].xml', $types);
            }
        }
    }

    private static function guid(): string
    {
        $hex = strtoupper(bin2hex(random_bytes(16)));

        return '{'.substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20).'}';
    }

    /**
     * Slide markers ({{#…}}, {{?…}}) in a slide, in order.
     *
     * @return list<string>
     */
    private function markersIn(string $xml): array
    {
        if (! str_contains($xml, '{')) {
            return [];
        }
        $doc = new DOMDocument;
        if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
            return [];
        }
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('a', self::NS_A);

        $markers = [];
        foreach ($xpath->query('//a:p') as $paragraph) {
            $joined = '';
            foreach ($xpath->query('./a:r/a:t', $paragraph) as $t) {
                $joined .= $t->textContent;
            }
            preg_match_all(self::PLACEHOLDER, $joined, $matches);
            foreach ($matches[1] as $key) {
                $key = trim($key);
                if (preg_match(self::MARKER, $key)) {
                    $markers[] = $key;
                }
            }
        }

        return $markers;
    }

    /**
     * A number compared with a value, as in {{?Challenge.Teams.Anzahl<10}} (also > and =).
     * Null when the key is no comparison or the value is no number. An absent program counts as 0.
     */
    private function comparison(string $key): ?bool
    {
        if (! preg_match('/^(.+?)(<|>|=)(-?\d+(?:[.,]\d+)?)$/u', $key, $m)) {
            return null;
        }
        $value = $this->values[$m[1]] ?? ($this->isAbsent($m[1]) ? '0' : null);
        $value = $value === null ? null : str_replace(',', '.', trim($value));
        if ($value === null || ! is_numeric($value)) {
            return null;
        }
        $number = (float) str_replace(',', '.', $m[3]);

        return match ($m[2]) {
            '<' => (float) $value < $number,
            '>' => (float) $value > $number,
            default => (float) $value == $number,
        };
    }

    /** Explicit condition, else "has a value / entries / images". Null when nothing is known by that name. */
    private function condition(string $key): ?bool
    {
        if (array_key_exists($key, $this->conditions)) {
            return $this->conditions[$key];
        }
        if (array_key_exists($key, $this->values)) {
            return trim($this->values[$key]) !== '';
        }
        if (array_key_exists($key, $this->lists)) {
            return $this->lists[$key] !== [];
        }
        if (array_key_exists($key, $this->images)) {
            return $this->images[$key] !== [];
        }

        return null;
    }

    /**
     * Swap pictures whose alt text, title or name holds a placeholder.
     */
    private function fillImages(DOMDocument $doc, string $partName): bool
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('p', self::NS_P);
        $xpath->registerNamespace('r', self::NS_R);

        $changed = false;
        $rels = null;

        $this->textBoxesToPictures($doc, $xpath);

        foreach (iterator_to_array($xpath->query('//p:pic')) as $pic) {
            $props = $xpath->query('./p:nvPicPr/p:cNvPr', $pic)->item(0);
            if (! $props instanceof DOMElement) {
                continue;
            }
            $label = $props->getAttribute('descr').' '.$props->getAttribute('title').' '.$props->getAttribute('name');
            if (! preg_match(self::PLACEHOLDER, $label, $match)) {
                continue;
            }

            $key = trim($match[1]);
            $normalized = self::normalize($key);
            if (! array_key_exists($normalized, $this->images) && $this->isAbsent($normalized)) {
                $pic->parentNode->removeChild($pic);
                $changed = true;

                continue;
            }
            if (! array_key_exists($normalized, $this->images)) {
                $this->unknown[] = $key;

                continue;
            }

            $off = $xpath->query('./p:spPr/a:xfrm/a:off', $pic)->item(0);
            $ext = $xpath->query('./p:spPr/a:xfrm/a:ext', $pic)->item(0);
            if (! $off instanceof DOMElement || ! $ext instanceof DOMElement) {
                $this->unknown[] = $key;

                continue;
            }

            $files = array_values(array_filter(array_map(fn (string $bytes) => $this->imageInfo($bytes), $this->images[$normalized])));
            $parent = $pic->parentNode;
            $this->replaced[] = $key;
            $changed = true;

            if ($files === []) {
                $parent->removeChild($pic);

                continue;
            }

            $rels ??= $this->loadRels($partName);
            $boxX = (int) $off->getAttribute('x');
            $boxY = (int) $off->getAttribute('y');
            $boxW = (int) $ext->getAttribute('cx');
            $boxH = (int) $ext->getAttribute('cy');
            $slotW = intdiv($boxW, count($files));
            $gap = count($files) > 1 ? (int) round($slotW * 0.08) : 0;
            $nextId = $this->maxShapeId($xpath);

            foreach ($files as $index => $file) {
                $copy = $index === count($files) - 1 ? $pic : $pic->cloneNode(true);
                if ($copy !== $pic) {
                    $parent->insertBefore($copy, $pic);
                }

                $copyProps = $xpath->query('./p:nvPicPr/p:cNvPr', $copy)->item(0);
                $copyProps->setAttribute('descr', '');
                if ($copy !== $pic) {
                    $copyProps->setAttribute('id', (string) ++$nextId);
                }

                $availW = max(1, $slotW - $gap);
                $scale = min($availW / $file['width'], $boxH / $file['height']);
                $w = (int) round($file['width'] * $scale);
                $h = (int) round($file['height'] * $scale);
                $copyOff = $xpath->query('./p:spPr/a:xfrm/a:off', $copy)->item(0);
                $copyExt = $xpath->query('./p:spPr/a:xfrm/a:ext', $copy)->item(0);
                $copyOff->setAttribute('x', (string) ($boxX + $index * $slotW + intdiv($slotW - $w, 2)));
                $copyOff->setAttribute('y', (string) ($boxY + intdiv($boxH - $h, 2)));
                $copyExt->setAttribute('cx', (string) $w);
                $copyExt->setAttribute('cy', (string) $h);

                $this->pointBlipAt($xpath, $copy, $this->addImageRel($rels, $file));
            }
        }

        if ($rels !== null) {
            $this->zip->addFromString($rels['name'], (string) $rels['doc']->saveXML());
        }

        return $changed;
    }

    /**
     * A text box holding nothing but one image placeholder becomes a picture with that
     * placeholder as alt text, in the box's frame. Typing {{Logos}} is easier than alt text.
     */
    private function textBoxesToPictures(DOMDocument $doc, DOMXPath $xpath): void
    {
        if ($this->images === []) {
            return;
        }

        foreach (iterator_to_array($xpath->query('//p:sp[p:txBody]')) as $shape) {
            $text = '';
            foreach ($xpath->query('./p:txBody//a:t', $shape) as $t) {
                $text .= $t->textContent;
            }
            if (! preg_match('/^\s*\{\{\s*([^{}]+?)\s*\}\}\s*$/u', $text, $match)) {
                continue;
            }
            if (! array_key_exists(self::normalize($match[1]), $this->images)) {
                continue;
            }

            $xfrm = $xpath->query('./p:spPr/a:xfrm', $shape)->item(0);
            $props = $xpath->query('./p:nvSpPr/p:cNvPr', $shape)->item(0);
            if (! $xfrm instanceof DOMElement || ! $props instanceof DOMElement) {
                continue;
            }

            $pic = $doc->createElementNS(self::NS_P, 'p:pic');
            $nv = $pic->appendChild($doc->createElementNS(self::NS_P, 'p:nvPicPr'));
            $cNvPr = $nv->appendChild($doc->createElementNS(self::NS_P, 'p:cNvPr'));
            $cNvPr->setAttribute('id', $props->getAttribute('id'));
            $cNvPr->setAttribute('name', $props->getAttribute('name') ?: 'Bild');
            $cNvPr->setAttribute('descr', '{{'.trim($match[1]).'}}');
            $cNvPicPr = $nv->appendChild($doc->createElementNS(self::NS_P, 'p:cNvPicPr'));
            $locks = $cNvPicPr->appendChild($doc->createElementNS(self::NS_A, 'a:picLocks'));
            $locks->setAttribute('noChangeAspect', '1');
            $nv->appendChild($doc->createElementNS(self::NS_P, 'p:nvPr'));

            $fill = $pic->appendChild($doc->createElementNS(self::NS_P, 'p:blipFill'));
            $fill->appendChild($doc->createElementNS(self::NS_A, 'a:blip'));
            $stretch = $fill->appendChild($doc->createElementNS(self::NS_A, 'a:stretch'));
            $stretch->appendChild($doc->createElementNS(self::NS_A, 'a:fillRect'));

            $spPr = $pic->appendChild($doc->createElementNS(self::NS_P, 'p:spPr'));
            $newXfrm = $spPr->appendChild($doc->createElementNS(self::NS_A, 'a:xfrm'));
            foreach (['off' => ['x', 'y'], 'ext' => ['cx', 'cy']] as $tag => $attrs) {
                $source = $xpath->query('./a:'.$tag, $xfrm)->item(0);
                $node = $newXfrm->appendChild($doc->createElementNS(self::NS_A, 'a:'.$tag));
                foreach ($attrs as $attr) {
                    $node->setAttribute($attr, $source instanceof DOMElement ? $source->getAttribute($attr) : '0');
                }
            }
            $geom = $spPr->appendChild($doc->createElementNS(self::NS_A, 'a:prstGeom'));
            $geom->setAttribute('prst', 'rect');
            $geom->appendChild($doc->createElementNS(self::NS_A, 'a:avLst'));

            $shape->parentNode->replaceChild($pic, $shape);
        }
    }

    /** @return array{bytes: string, width: int, height: int, ext: string, type: string}|null */
    private function imageInfo(string $bytes): ?array
    {
        $size = @getimagesizefromstring($bytes);
        if (! $size || ! isset(self::IMAGE_TYPES[$size[2]]) || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        [$ext, $type] = self::IMAGE_TYPES[$size[2]];

        return ['bytes' => $bytes, 'width' => $size[0], 'height' => $size[1], 'ext' => $ext, 'type' => $type];
    }

    /** @return array{name: string, doc: DOMDocument} */
    private function loadRels(string $partName): array
    {
        $name = dirname($partName).'/_rels/'.basename($partName).'.rels';
        $doc = new DOMDocument;
        $xml = $this->zip->getFromName($name);
        if ($xml === false || ! $doc->loadXML($xml, LIBXML_NONET)) {
            $doc->loadXML('<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.self::NS_REL.'"/>');
        }

        return ['name' => $name, 'doc' => $doc];
    }

    /**
     * @param  array{name: string, doc: DOMDocument}  $rels
     * @param  array{bytes: string, ext: string, type: string}  $file
     */
    private function addImageRel(array $rels, array $file): string
    {
        $hash = sha1($file['bytes']);
        if (! isset($this->media[$hash])) {
            $this->media[$hash] = 'ppt/media/flow_'.substr($hash, 0, 12).'.'.$file['ext'];
            $this->zip->addFromString($this->media[$hash], $file['bytes']);
            $this->extensions[$file['ext']] = true;
        }

        $doc = $rels['doc'];
        $ids = [];
        foreach ($doc->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $ids[$node->getAttribute('Id')] = true;
            }
        }
        $n = 1;
        while (isset($ids['rIdFlow'.$n])) {
            $n++;
        }
        $id = 'rIdFlow'.$n;

        $rel = $doc->createElementNS(self::NS_REL, 'Relationship');
        $rel->setAttribute('Id', $id);
        $rel->setAttribute('Type', self::REL_IMAGE);
        $rel->setAttribute('Target', '../media/'.basename($this->media[$hash]));
        $doc->documentElement->appendChild($rel);

        return $id;
    }

    /** Point the picture at the new image, drop cropping and vector (SVG) extensions of the old one. */
    private function pointBlipAt(DOMXPath $xpath, DOMElement $pic, string $relId): void
    {
        $blip = $xpath->query('./p:blipFill/a:blip', $pic)->item(0);
        if (! $blip instanceof DOMElement) {
            return;
        }
        $blip->setAttributeNS(self::NS_R, 'r:embed', $relId);
        foreach (iterator_to_array($xpath->query('./a:extLst', $blip)) as $extLst) {
            $blip->removeChild($extLst);
        }
        foreach (iterator_to_array($xpath->query('./p:blipFill/a:srcRect', $pic)) as $crop) {
            $crop->parentNode->removeChild($crop);
        }
    }

    private function maxShapeId(DOMXPath $xpath): int
    {
        $max = 0;
        foreach ($xpath->query('//p:cNvPr') as $props) {
            $max = max($max, (int) $props->getAttribute('id'));
        }

        return $max;
    }

    private function declareExtensions(ZipArchive $zip): void
    {
        if ($this->extensions === []) {
            return;
        }
        $xml = $zip->getFromName('[Content_Types].xml');
        $doc = new DOMDocument;
        if ($xml === false || ! $doc->loadXML($xml, LIBXML_NONET)) {
            return;
        }

        $known = [];
        foreach ($doc->getElementsByTagNameNS(self::NS_CT, 'Default') as $default) {
            $known[strtolower($default->getAttribute('Extension'))] = true;
        }

        $types = array_column(self::IMAGE_TYPES, 1, 0);
        foreach (array_keys($this->extensions) as $ext) {
            if (isset($known[$ext])) {
                continue;
            }
            $default = $doc->createElementNS(self::NS_CT, 'Default');
            $default->setAttribute('Extension', $ext);
            $default->setAttribute('ContentType', $types[$ext]);
            $doc->documentElement->insertBefore($default, $doc->documentElement->firstChild);
        }

        $zip->addFromString('[Content_Types].xml', (string) $doc->saveXML());
    }

    private function fillDocument(DOMDocument $doc): bool
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('a', self::NS_A);

        $changed = false;

        // Lists first: group columns, table rows, then paragraphs outside tables.
        foreach (iterator_to_array($xpath->query('//a:tbl')) as $table) {
            while ($this->expandColumn($xpath, $table)) {
                $changed = true;
            }
        }
        foreach (iterator_to_array($xpath->query('//a:tr')) as $row) {
            $changed = $this->expand($xpath, $row) || $changed;
        }
        foreach (iterator_to_array($xpath->query('//a:p[not(ancestor::a:tbl)]')) as $paragraph) {
            $changed = $this->expand($xpath, $paragraph) || $changed;
        }

        // A slide repeated per group: a paragraph naming members repeats per member.
        $context = $this->slideContext;
        if ($context !== null && isset($this->columnLists[$context['prefix']])) {
            $paragraphs = iterator_to_array($xpath->query('//a:p'));
            $changed = $this->fillWithItem($xpath, $paragraphs, $context['prefix'], $context['item'], false, true) || $changed;
        }

        $general = fn (string $key): ?string => $this->general($key);
        foreach ($xpath->query('//a:p') as $paragraph) {
            $changed = $this->fillParagraph($xpath, $paragraph, $general) || $changed;
        }

        return $this->applyInlineFormatting($xpath) || $changed;
    }

    /**
     * Values may carry <i> and <b>, as the official program names do ("<i>FIRST</i> LEGO League").
     * A run holding such tags is split into runs of its own formatting, italic or bold where tagged.
     */
    private function applyInlineFormatting(DOMXPath $xpath): bool
    {
        $changed = false;
        foreach (iterator_to_array($xpath->query('//a:r[a:t[contains(., "<")]]')) as $run) {
            $t = $xpath->query('./a:t', $run)->item(0);
            $text = (string) $t->textContent;
            if (! preg_match('#</?(i|b|em|strong)>#i', $text)) {
                continue;
            }
            $parts = preg_split('#(</?(?:i|b|em|strong)>)#i', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $italic = 0;
            $bold = 0;
            foreach ($parts as $part) {
                $tag = strtolower($part);
                if (in_array($tag, ['<i>', '<em>'], true)) {
                    $italic++;
                } elseif (in_array($tag, ['</i>', '</em>'], true)) {
                    $italic = max(0, $italic - 1);
                } elseif (in_array($tag, ['<b>', '<strong>'], true)) {
                    $bold++;
                } elseif (in_array($tag, ['</b>', '</strong>'], true)) {
                    $bold = max(0, $bold - 1);
                } else {
                    $copy = $run->cloneNode(true);
                    $xpath->query('./a:t', $copy)->item(0)->textContent = $part;
                    if ($italic > 0 || $bold > 0) {
                        $rPr = $xpath->query('./a:rPr', $copy)->item(0);
                        if (! $rPr instanceof DOMElement) {
                            $rPr = $copy->ownerDocument->createElementNS(self::NS_A, 'a:rPr');
                            $copy->insertBefore($rPr, $copy->firstChild);
                        }
                        if ($italic > 0) {
                            $rPr->setAttribute('i', '1');
                        }
                        if ($bold > 0) {
                            $rPr->setAttribute('b', '1');
                        }
                    }
                    $run->parentNode->insertBefore($copy, $run);
                }
            }
            $run->parentNode->removeChild($run);
            $changed = true;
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

                    return self::text($item[$field] ?? null);
                }

                return $this->general($key);
            };

            $paragraphs = $copy->localName === 'p' ? [$copy] : iterator_to_array($xpath->query('.//a:p', $copy));
            foreach ($paragraphs as $paragraph) {
                $this->fillParagraph($xpath, $paragraph, $resolve);
            }
        }

        $parent->removeChild($element);

        return true;
    }

    /**
     * Repeat the table column that holds a group list placeholder once per group. The
     * columns share the width of the pattern column, so the table keeps its width.
     * Inside a cell, a paragraph naming members repeats once per member.
     */
    private function expandColumn(DOMXPath $xpath, DOMElement $table): bool
    {
        if ($this->columnLists === []) {
            return false;
        }

        $rows = iterator_to_array($xpath->query('./a:tr', $table));
        $found = null;
        foreach ($rows as $row) {
            foreach (iterator_to_array($xpath->query('./a:tc', $row)) as $index => $cell) {
                $prefix = $this->listPrefixIn($xpath, $cell, $this->columnLists);
                if ($prefix !== null) {
                    $found = [$index, $prefix];
                    break 2;
                }
            }
        }
        if ($found === null) {
            return false;
        }
        [$index, $prefix] = $found;

        $items = $this->lists[$prefix] ?: [[]];
        $isEmpty = $this->lists[$prefix] === [];
        $count = count($items);

        $gridCol = $xpath->query('./a:tblGrid/a:gridCol', $table)->item($index);
        if ($gridCol instanceof DOMElement) {
            $width = intdiv((int) $gridCol->getAttribute('w'), $count);
            for ($i = 0; $i < $count; $i++) {
                $copy = $gridCol->cloneNode(true);
                $copy->setAttribute('w', (string) $width);
                $gridCol->parentNode->insertBefore($copy, $gridCol);
            }
            $gridCol->parentNode->removeChild($gridCol);
        }

        foreach ($rows as $row) {
            $cell = $xpath->query('./a:tc', $row)->item($index);
            if (! $cell instanceof DOMElement) {
                continue;
            }
            foreach ($items as $item) {
                $copy = $cell->cloneNode(true);
                $cell->parentNode->insertBefore($copy, $cell);
                $this->fillWithItem($xpath, iterator_to_array($xpath->query('.//a:p', $copy)), $prefix, $item, $isEmpty, false);
            }
            $cell->parentNode->removeChild($cell);
        }

        return true;
    }

    /**
     * Fill paragraphs with one list item. A paragraph naming a field that holds several
     * texts (the members of a group) is repeated once per text; with none it stays blank.
     *
     * @param  list<DOMElement>  $paragraphs
     * @param  array<string, string|list<string>>  $item
     */
    private function fillWithItem(DOMXPath $xpath, array $paragraphs, string $prefix, array $item, bool $isEmpty, bool $onlyMultiple): bool
    {
        $changed = false;
        foreach ($paragraphs as $paragraph) {
            $multiple = null;
            foreach ($this->keysIn($xpath, $paragraph) as $key) {
                if (str_starts_with($key, $prefix.'.') && is_array($item[substr($key, strlen($prefix) + 1)] ?? null)) {
                    $multiple = substr($key, strlen($prefix) + 1);
                    break;
                }
            }
            if ($multiple === null && $onlyMultiple) {
                continue;
            }

            $resolver = fn (?string $override) => function (string $key) use ($prefix, $item, $isEmpty, $multiple, $override): ?string {
                if (! str_starts_with($key, $prefix.'.')) {
                    return $this->general($key);
                }
                $field = substr($key, strlen($prefix) + 1);
                if ($isEmpty) {
                    return '';
                }
                if ($field === $multiple) {
                    return $override;
                }

                return self::text($item[$field] ?? null);
            };

            if ($multiple === null) {
                $changed = $this->fillParagraph($xpath, $paragraph, $resolver(null)) || $changed;

                continue;
            }

            foreach ($item[$multiple] ?: [''] as $text) {
                $copy = $paragraph->cloneNode(true);
                $paragraph->parentNode->insertBefore($copy, $paragraph);
                $this->fillParagraph($xpath, $copy, $resolver($text));
            }
            $paragraph->parentNode->removeChild($paragraph);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Normalized placeholder keys in a paragraph.
     *
     * @return list<string>
     */
    private function keysIn(DOMXPath $xpath, DOMElement $paragraph): array
    {
        $joined = '';
        foreach ($xpath->query('./a:r/a:t', $paragraph) as $t) {
            $joined .= $t->textContent;
        }
        preg_match_all(self::PLACEHOLDER, $joined, $matches);

        return array_map(fn (string $key) => self::normalize($key), $matches[1]);
    }

    /** Whether the key belongs to a program the event lacks. */
    private function isAbsent(string $key): bool
    {
        foreach ($this->absent as $prefix) {
            if ($key === $prefix || str_starts_with($key, $prefix.'.')) {
                return true;
            }
        }

        return false;
    }

    /** @param  string|list<string>|null  $value */
    private static function text(string|array|null $value): ?string
    {
        return is_array($value) ? implode(', ', $value) : $value;
    }

    /** The longest list prefix used by the first list placeholder in the element, if any. */
    /**
     * @param  array<string, true>|null  $only  restrict to these prefixes
     */
    private function listPrefixIn(DOMXPath $xpath, DOMElement $element, ?array $only = null): ?string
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
                    if ($prefix === ($this->slideContext['prefix'] ?? null) || ($only !== null && ! isset($only[$prefix]))) {
                        continue;
                    }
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
            $value = preg_match(self::MARKER, $key) ? '' : $resolve(self::normalize($key));
            if ($value === null && $this->isAbsent(self::normalize($key))) {
                $value = '';
            }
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
