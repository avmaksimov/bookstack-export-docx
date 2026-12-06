<?php
namespace DocxExport;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Seed Pandoc's native TOC field with immediately usable internal links. */
final class Toc
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public static function prepare(string $file, string $type): void
    {
        if ($type === 'page') {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot open generated DOCX');
        }
        try {
            $xml = $zip->getFromName('word/document.xml');
            $doc = new DOMDocument();
            if (!is_string($xml) || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Cannot read generated DOCX document');
            }
            $xp = new DOMXPath($doc);
            $xp->registerNamespace('w', self::W);
            $controls = $xp->query('//w:body/w:sdt[w:sdtContent//w:instrText[starts-with(normalize-space(.), "TOC ")]]');
            // Avoid collisions with Pandoc's existing bookmarks and BookStack links.
            $usedNames = [];
            $nextId = 0;
            foreach ($xp->query('//w:bookmarkStart/@w:name') as $name) {
                $usedNames[strtolower($name->value)] = true;
            }
            foreach ($xp->query('//w:bookmarkStart/@w:id | //w:bookmarkEnd/@w:id') as $id) {
                $nextId = max($nextId, (int) $id->value + 1);
            }
            $sequence = 0;
            $entries = [];
            foreach ($xp->query('//w:body//w:p[w:pPr/w:pStyle]') as $p) {
                $style = $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
                if (!preg_match('/^Heading([1-6])$/D', $style, $m)) {
                    continue;
                }
                $text = '';
                foreach ($xp->query('.//w:t', $p) as $t) {
                    $text .= $t->textContent;
                }
                if (trim($text) === '') {
                    continue;
                }
                do {
                    $anchor = '_bs_toc_' . (++$sequence);
                } while (isset($usedNames[strtolower($anchor)]));
                $usedNames[strtolower($anchor)] = true;
                $id = (string) $nextId++;
                $start = self::element($p, 'bookmarkStart', ['id' => $id, 'name' => $anchor]);
                // Put the start after paragraph properties, before any heading runs.
                $properties = $xp->query('w:pPr', $p)->item(0);
                $p->insertBefore($start, $properties ? $properties->nextSibling : $p->firstChild);
                self::element($p, 'bookmarkEnd', ['id' => $id]);
                $entries[] = [(int) $m[1], $text, $anchor];
            }
            if ($controls->length === 0 && !$entries) {
                return;
            }
            if ($controls->length !== 1) {
                throw new RuntimeException('Unrecognized Pandoc TOC');
            }
            $control = $controls->item(0);
            $content = $xp->query('w:sdtContent', $control)->item(0);
            if (!$entries) {
                // An empty entity has no meaningful table of contents.
                $control->parentNode->removeChild($control);
            } else {
                while ($content->firstChild) {
                    $content->removeChild($content->firstChild);
                }
                foreach ($entries as $i => [$level, $text, $anchor]) {
                    $p = self::element($content, 'p');
                    $pr = self::element($p, 'pPr');
                    self::element($pr, 'pStyle', ['val' => 'TOC' . $level]);
                    if ($i === 0) {
                        self::element(self::element($p, 'r'), 'fldChar', ['fldCharType' => 'begin', 'dirty' => 'true']);
                        $instruction = self::element(self::element($p, 'r'), 'instrText');
                        $instruction->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                        $instruction->appendChild($doc->createTextNode(' TOC \\o "1-6" \\h \\z \\u '));
                        self::element(self::element($p, 'r'), 'fldChar', ['fldCharType' => 'separate']);
                    }
                    $link = self::element($p, 'hyperlink', ['anchor' => $anchor, 'history' => '1']);
                    $run = self::element($link, 'r');
                    self::element(self::element($run, 'rPr'), 'rStyle', ['val' => 'Hyperlink']);
                    $t = self::element($run, 't');
                    $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    $t->appendChild($doc->createTextNode($text));
                    if ($i === count($entries) - 1) {
                        self::element(self::element($p, 'r'), 'fldChar', ['fldCharType' => 'end']);
                    }
                }
            }
            if ($entries) {
                self::prepareStyles($zip);
                self::requestFieldUpdate($zip);
            }
            // Cached links work without pagination; the editor computes page numbers.
            $result = $doc->saveXML();
            if ($result === false || !$zip->addFromString('word/document.xml', $result)) {
                throw new RuntimeException('Cannot write DOCX TOC');
            }
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Cannot close generated DOCX');
            }
        }
    }

    /** Define actual paragraph styles, so editors retain hierarchy on TOC refresh. */
    private static function prepareStyles(ZipArchive $zip): void
    {
        $doc = self::readPart($zip, 'word/styles.xml');
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);
        for ($level = 1; $level <= 6; $level++) {
            $id = 'TOC' . $level;
            foreach (iterator_to_array($xp->query('/w:styles/w:style[@w:styleId="' . $id . '"]')) as $existing) {
                $existing->parentNode->removeChild($existing);
            }
            $style = self::element($doc->documentElement, 'style', ['type' => 'paragraph', 'styleId' => $id]);
            self::element($style, 'name', ['val' => 'toc ' . $level]);
            self::element($style, 'basedOn', ['val' => 'Normal']);
            $pr = self::element($style, 'pPr');
            self::element($pr, 'spacing', ['before' => '0', 'after' => '60', 'line' => '240', 'lineRule' => 'auto']);
            self::element($pr, 'ind', ['left' => (string) (($level - 1) * 240), 'right' => '0', 'firstLine' => '0']);
        }
        self::writePart($zip, 'word/styles.xml', $doc);
    }

    /** Request recalculation on opening; actual pagination is editor-dependent. */
    private static function requestFieldUpdate(ZipArchive $zip): void
    {
        $doc = self::readPart($zip, 'word/settings.xml');
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);
        $root = $doc->documentElement;
        $node = $xp->query('/w:settings/w:updateFields')->item(0);
        if (!$node) {
            $node = self::element($root, 'updateFields');
            // Keep the settings in their OOXML sequence, before later settings.
            $next = $xp->query('/w:settings/*[self::w:hdrShapeDefaults or self::w:footnotePr or self::w:endnotePr or self::w:compat or self::w:docVars or self::w:rsids or self::w:attachedSchema or self::w:themeFontLang or self::w:clrSchemeMapping or self::w:decimalSymbol or self::w:listSeparator or namespace-uri() != "' . self::W . '"]')->item(0);
            if ($next) {
                $root->insertBefore($node, $next);
            }
        }
        $node->setAttributeNS(self::W, 'w:val', 'true');
        self::writePart($zip, 'word/settings.xml', $doc);
    }

    private static function readPart(ZipArchive $zip, string $part): DOMDocument
    {
        $xml = $zip->getFromName($part);
        $doc = new DOMDocument();
        if (!is_string($xml) || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('Cannot read generated DOCX part: ' . $part);
        }
        return $doc;
    }

    private static function writePart(ZipArchive $zip, string $part, DOMDocument $doc): void
    {
        $xml = $doc->saveXML();
        if ($xml === false || !$zip->addFromString($part, $xml)) {
            throw new RuntimeException('Cannot write generated DOCX part: ' . $part);
        }
    }

    private static function element(DOMElement $parent, string $name, array $attributes = []): DOMElement
    {
        $node = $parent->ownerDocument->createElementNS(self::W, 'w:' . $name);
        foreach ($attributes as $key => $value) {
            $node->setAttributeNS(self::W, 'w:' . $key, $value);
        }
        $parent->appendChild($node);
        return $node;
    }
}
