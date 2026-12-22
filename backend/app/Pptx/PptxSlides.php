<?php

namespace App\Pptx;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * The slide list of a .pptx: read it in show order, copy a slide right after another,
 * remove a slide. Keeps presentation.xml, its relationships, the content types and
 * PowerPoint's sections in step, so PowerPoint opens the file without repair.
 */
final class PptxSlides
{
    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const NS_CT = 'http://schemas.openxmlformats.org/package/2006/content-types';

    private const NS_P14 = 'http://schemas.microsoft.com/office/powerpoint/2010/main';

    private const REL_SLIDE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide';

    private const REL_NOTES = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide';

    private const CT_SLIDE = 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml';

    private DOMDocument $presentation;

    private DOMDocument $rels;

    private DOMDocument $types;

    public function __construct(private readonly ZipArchive $zip)
    {
        $this->presentation = $this->load('ppt/presentation.xml');
        $this->rels = $this->load('ppt/_rels/presentation.xml.rels');
        $this->types = $this->load('[Content_Types].xml');
    }

    /**
     * Slide part names in show order.
     *
     * @return list<string>
     */
    public function ordered(): array
    {
        $targets = [];
        foreach ($this->relationships() as $rel) {
            $targets[$rel->getAttribute('Id')] = $this->partName($rel->getAttribute('Target'));
        }

        $parts = [];
        foreach ($this->slideIds() as $sldId) {
            $id = $sldId->getAttributeNS(self::NS_R, 'id');
            if (isset($targets[$id])) {
                $parts[] = $targets[$id];
            }
        }

        return $parts;
    }

    /**
     * Copy a slide and place the copy right after $afterPart. Notes stay with the original.
     *
     * @return string the new part name
     */
    public function copyAfter(string $sourcePart, string $afterPart): string
    {
        $number = 1;
        while ($this->zip->locateName("ppt/slides/slide{$number}.xml") !== false) {
            $number++;
        }
        $newPart = "ppt/slides/slide{$number}.xml";

        $this->zip->addFromString($newPart, (string) $this->zip->getFromName($sourcePart));

        $sourceRels = $this->zip->getFromName($this->relsName($sourcePart));
        if ($sourceRels !== false) {
            $doc = new DOMDocument;
            $doc->loadXML($sourceRels, LIBXML_NONET);
            foreach (iterator_to_array($doc->getElementsByTagNameNS(self::NS_REL, 'Relationship')) as $rel) {
                if ($rel->getAttribute('Type') === self::REL_NOTES) {
                    $rel->parentNode->removeChild($rel);
                }
            }
            $this->zip->addFromString($this->relsName($newPart), (string) $doc->saveXML());
        }

        $override = $this->types->createElementNS(self::NS_CT, 'Override');
        $override->setAttribute('PartName', '/'.$newPart);
        $override->setAttribute('ContentType', self::CT_SLIDE);
        $this->types->documentElement->appendChild($override);

        $relId = $this->freeRelId();
        $rel = $this->rels->createElementNS(self::NS_REL, 'Relationship');
        $rel->setAttribute('Id', $relId);
        $rel->setAttribute('Type', self::REL_SLIDE);
        $rel->setAttribute('Target', 'slides/slide'.$number.'.xml');
        $this->rels->documentElement->appendChild($rel);

        $after = $this->slideIdOf($afterPart);
        $newId = $this->freeSlideId();
        $sldId = $this->presentation->createElementNS(self::NS_P, 'p:sldId');
        $sldId->setAttribute('id', (string) $newId);
        $sldId->setAttributeNS(self::NS_R, 'r:id', $relId);
        $after->parentNode->insertBefore($sldId, $after->nextSibling);

        foreach ($this->sectionEntries((int) $after->getAttribute('id')) as $entry) {
            $copy = $this->presentation->createElementNS(self::NS_P14, 'p14:sldId');
            $copy->setAttribute('id', (string) $newId);
            $entry->parentNode->insertBefore($copy, $entry->nextSibling);
        }

        return $newPart;
    }

    /** Remove a slide with its relationships and notes. */
    public function remove(string $part): void
    {
        $sldId = $this->slideIdOf($part);
        $relId = $sldId->getAttributeNS(self::NS_R, 'id');
        foreach ($this->sectionEntries((int) $sldId->getAttribute('id')) as $entry) {
            $entry->parentNode->removeChild($entry);
        }
        $sldId->parentNode->removeChild($sldId);

        foreach ($this->relationships() as $rel) {
            if ($rel->getAttribute('Id') === $relId) {
                $rel->parentNode->removeChild($rel);
            }
        }

        $slideRels = $this->zip->getFromName($this->relsName($part));
        if ($slideRels !== false) {
            $doc = new DOMDocument;
            $doc->loadXML($slideRels, LIBXML_NONET);
            foreach ($doc->getElementsByTagNameNS(self::NS_REL, 'Relationship') as $rel) {
                if ($rel->getAttribute('Type') === self::REL_NOTES) {
                    $notes = $this->resolve(dirname($part), $rel->getAttribute('Target'));
                    $this->deletePart($notes);
                }
            }
        }
        $this->deletePart($part);
    }

    /** Write the changed package parts back. */
    public function save(): void
    {
        $this->zip->addFromString('ppt/presentation.xml', (string) $this->presentation->saveXML());
        $this->zip->addFromString('ppt/_rels/presentation.xml.rels', (string) $this->rels->saveXML());
        $this->zip->addFromString('[Content_Types].xml', (string) $this->types->saveXML());
    }

    private function deletePart(string $part): void
    {
        $this->zip->deleteName($part);
        $this->zip->deleteName($this->relsName($part));
        foreach (iterator_to_array($this->types->getElementsByTagNameNS(self::NS_CT, 'Override')) as $override) {
            if ($override->getAttribute('PartName') === '/'.$part) {
                $override->parentNode->removeChild($override);
            }
        }
    }

    private function slideIdOf(string $part): DOMElement
    {
        $relIds = [];
        foreach ($this->relationships() as $rel) {
            if ($this->partName($rel->getAttribute('Target')) === $part) {
                $relIds[] = $rel->getAttribute('Id');
            }
        }
        foreach ($this->slideIds() as $sldId) {
            if (in_array($sldId->getAttributeNS(self::NS_R, 'id'), $relIds, true)) {
                return $sldId;
            }
        }

        throw new \RuntimeException("Folie {$part} fehlt in der Präsentation.");
    }

    /** @return list<DOMElement> */
    private function slideIds(): array
    {
        return iterator_to_array($this->presentation->getElementsByTagNameNS(self::NS_P, 'sldId'));
    }

    /** @return list<DOMElement> */
    private function relationships(): array
    {
        return iterator_to_array($this->rels->getElementsByTagNameNS(self::NS_REL, 'Relationship'));
    }

    /** @return list<DOMElement> section entries (PowerPoint 2010+) of a slide id */
    private function sectionEntries(int $slideId): array
    {
        $xpath = new DOMXPath($this->presentation);
        $xpath->registerNamespace('p14', self::NS_P14);

        return iterator_to_array($xpath->query("//p14:sectionLst//p14:sldId[@id='{$slideId}']"));
    }

    private function freeSlideId(): int
    {
        $max = 255;
        foreach ($this->slideIds() as $sldId) {
            $max = max($max, (int) $sldId->getAttribute('id'));
        }

        return $max + 1;
    }

    private function freeRelId(): string
    {
        $taken = [];
        foreach ($this->relationships() as $rel) {
            $taken[$rel->getAttribute('Id')] = true;
        }
        $n = 1;
        while (isset($taken['rIdFlowSlide'.$n])) {
            $n++;
        }

        return 'rIdFlowSlide'.$n;
    }

    private function partName(string $target): string
    {
        return $this->resolve('ppt', $target);
    }

    private function resolve(string $baseDir, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $parts = explode('/', $baseDir.'/'.$target);
        $out = [];
        foreach ($parts as $part) {
            if ($part === '..') {
                array_pop($out);
            } elseif ($part !== '.' && $part !== '') {
                $out[] = $part;
            }
        }

        return implode('/', $out);
    }

    private function relsName(string $part): string
    {
        return dirname($part).'/_rels/'.basename($part).'.rels';
    }

    private function load(string $name): DOMDocument
    {
        $doc = new DOMDocument;
        $xml = $this->zip->getFromName($name);
        if ($xml === false || ! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
            throw new \RuntimeException("{$name} fehlt oder ist beschädigt.");
        }

        return $doc;
    }
}
