<?php
namespace DocxExport;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Adjust generated Word geometry and pagination without changing embedded media. */
final class DocxLayout
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const EMU_PER_TWIP = 635;

    public static function prepare(string $file): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot open generated DOCX for layout');
        }
        try {
            $xml = $zip->getFromName('word/document.xml');
            $doc = new DOMDocument();
            if (!is_string($xml) || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Cannot read generated DOCX layout');
            }
            if (self::adjust($doc) && !$zip->addFromString('word/document.xml', $doc->saveXML())) {
                throw new RuntimeException('Cannot write DOCX layout');
            }
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Cannot close generated DOCX layout');
            }
        }
    }

    public static function adjust(DOMDocument $doc): bool
    {
        $xp = new DOMXPath($doc);
        foreach (['w'=>self::W, 'wp'=>'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
            'a'=>'http://schemas.openxmlformats.org/drawingml/2006/main', 'pic'=>'http://schemas.openxmlformats.org/drawingml/2006/picture'] as $prefix => $ns) {
            $xp->registerNamespace($prefix, $ns);
        }
        $changed = false;
        // Nested tables have their own layout constraints; do not guess their widths.
        foreach ($xp->query('//w:tbl[not(ancestor::w:tbl)]') as $table) {
            $grid = [];
            foreach ($xp->query('./w:tblGrid/w:gridCol', $table) as $col) {
                $grid[] = (int) $col->getAttributeNS(self::W, 'w');
            }
            if (!$grid || min($grid) <= 0) {
                continue;
            }
            // Use one upper bound for square icons in narrow columns, without
            // enlarging any original image. Avoid tiny/degenerate columns.
            $narrow = array_filter($grid, static fn($w) => $w >= 240 && $w <= 650);
            $iconLimit = $narrow ? min(320, min($narrow) - 100) : 320;
            $rows = iterator_to_array($xp->query('./w:tr', $table));
            foreach ($rows as $row) {
                $position = (int) $xp->evaluate('string(w:trPr/w:gridBefore/@w:val)', $row);
                $compact = true;
                $cells = $xp->query('./w:tc', $row);
                foreach ($cells as $cell) {
                    $span = max(1, (int) $xp->evaluate('string(w:tcPr/w:gridSpan/@w:val)', $cell));
                    if ($position < 0 || $span > count($grid) - $position) {
                        $compact = false;
                        break;
                    }
                    $width = array_sum(array_slice($grid, $position, $span));
                    $position += $span;
                    if ($xp->query('.//w:tbl', $cell)->length) {
                        $compact = false;
                        continue;
                    }
                    // Explicit preferred cell widths prevent editors from
                    // recalculating individual widths around inline pictures.
                    if ($xp->evaluate('string(w:tblPr/w:tblLayout/@w:type)', $table) === 'fixed') {
                        $pr = self::cellProperties($xp, $cell);
                        $preferred = $xp->query('./w:tcW', $pr)->item(0);
                        if (!$preferred) {
                            $preferred = self::element($cell, 'tcW');
                            $pr->insertBefore($preferred, $xp->query('./*[not(self::w:cnfStyle)]', $pr)->item(0));
                            $changed = true;
                        }
                        foreach (['type'=>'dxa', 'w'=>(string)$width] as $key => $value) {
                            if ($preferred->getAttributeNS(self::W, $key) !== $value) {
                                $preferred->setAttributeNS(self::W, 'w:' . $key, $value);
                                $changed = true;
                            }
                        }
                    }
                    $pictureOnly = self::isPictureCell($xp, $cell);
                    // Pandoc's default Table style has 108 twips on each side.
                    // Use smaller explicit margins in very narrow cells, unless
                    // the generated document already specifies cell/table margins.
                    $margins = $xp->query('./w:tcPr/w:tcMar | ../../w:tblPr/w:tblCellMar', $cell);
                    $padding = 216;
                    if ($margins->length === 0 && $width <= 650) {
                        $pr = $xp->query('./w:tcPr', $cell)->item(0);
                        if (!$pr) {
                            $pr = self::element($cell, 'tcPr');
                            $cell->insertBefore($pr, $cell->firstChild);
                        }
                        // tcMar precedes textDirection, tcFitText, vAlign and later properties.
                        $mar = self::element($cell, 'tcMar');
                        $before = $xp->query('./w:textDirection | ./w:tcFitText | ./w:vAlign | ./w:hideMark | ./w:headers | ./w:cellIns | ./w:cellDel | ./w:cellMerge | ./w:tcPrChange', $pr)->item(0);
                        $pr->insertBefore($mar, $before);
                        foreach (['top'=>0,'left'=>40,'bottom'=>0,'right'=>40] as $side => $value) {
                            $m = self::element($cell, $side);
                            $m->setAttributeNS(self::W, 'w:w', (string)$value);
                            $m->setAttributeNS(self::W, 'w:type', 'dxa');
                            $mar->appendChild($m);
                        }
                        $padding = 80;
                        $changed = true;
                    } elseif ($margins->length) {
                        // Respect explicit dxa margins, with cell margins taking precedence.
                        $padding = 0;
                        foreach (['left', 'right'] as $side) {
                            $m = $xp->query('./w:tcPr/w:tcMar/w:' . $side, $cell)->item(0)
                                ?? $xp->query('../../w:tblPr/w:tblCellMar/w:' . $side, $cell)->item(0);
                            $padding += $m && $m->getAttributeNS(self::W, 'type') === 'dxa'
                                ? max(0, (int) $m->getAttributeNS(self::W, 'w')) : 108;
                        }
                    }
                    $available = $width - $padding - 20; // small allowance for cell borders
                    if ($available <= 0) {
                        $compact = false;
                        continue;
                    }
                    // Word inline picture and DrawingML transform must agree.
                    // Resize the display only; never upscale or re-encode media.
                    $pictureHeight = 0;
                    foreach ($xp->query('.//wp:inline[.//pic:pic]', $cell) as $inline) {
                        $extent = $xp->query('./wp:extent', $inline)->item(0);
                        $transform = $xp->query('.//pic:spPr/a:xfrm/a:ext', $inline)->item(0);
                        if (!$extent || !$transform) {
                            $compact = false;
                            continue;
                        }
                        $cx = (int) $extent->getAttribute('cx');
                        $cy = (int) $extent->getAttribute('cy');
                        if ($cx <= 0 || $cy <= 0) {
                            $compact = false;
                            continue;
                        }
                        $limit = $available * self::EMU_PER_TWIP;
                        if ($pictureOnly && $width >= 240 && $width <= 650 && $cx / $cy >= 0.75 && $cx / $cy <= 1.33) {
                            $limit = min($limit, $iconLimit * self::EMU_PER_TWIP);
                        }
                        if ($cx > $limit) {
                            $cy = max(1, (int) floor($cy * ($limit / $cx)));
                            foreach ([$extent, $transform] as $size) {
                                $size->setAttribute('cx', (string) $limit);
                                $size->setAttribute('cy', (string) $cy);
                            }
                            $changed = true;
                        }
                        $pictureHeight += $cy / self::EMU_PER_TWIP;
                    }
                    if (self::centerPictureCell($xp, $cell)) {
                        $changed = true;
                    }
                    // Conservative heuristic, not pagination: only compact rows
                    // are marked cantSplit. Long text, nested tables, vertical
                    // merges and large images retain the editor's normal behavior.
                    if ($xp->query('./w:tcPr/w:vMerge | .//wp:anchor', $cell)->length) {
                        $compact = false;
                    }
                    $lines = 0;
                    $charsPerLine = max(1, (int) floor($available / 145));
                    foreach ($xp->query('./w:p', $cell) as $p) {
                        $text = '';
                        foreach ($xp->query('.//w:t', $p) as $t) {
                            $text .= $t->textContent;
                        }
                        $lines += max(1, (int) ceil(mb_strlen($text, 'UTF-8') / $charsPerLine));
                        $lines += $xp->query('.//w:br | .//w:tab', $p)->length;
                    }
                    if ($lines > 8 || $lines * 300 + $pictureHeight > 2400) {
                        $compact = false;
                    }
                }
                if ($compact && $cells->length && !$xp->query('./w:trPr/w:cantSplit', $row)->length) {
                    $pr = $xp->query('./w:trPr', $row)->item(0);
                    if (!$pr) {
                        $pr = self::element($row, 'trPr');
                        $row->insertBefore($pr, $row->firstChild);
                    }
                    $before = $xp->query('./w:trHeight | ./w:tblHeader | ./w:tblCellSpacing | ./w:jc | ./w:hidden | ./w:trPrChange', $pr)->item(0);
                    $pr->insertBefore(self::element($row, 'cantSplit'), $before);
                    $changed = true;
                }
            }
            if (self::keepHeaders($xp, $rows)) {
                $changed = true;
            }
        }
        if (self::spacePictures($xp)) {
            $changed = true;
        }
        $changed = self::styleCode($xp) || $changed;
        return $changed;
    }

    private static function cellProperties(DOMXPath $xp, DOMElement $cell): DOMElement
    {
        $pr = $xp->query('./w:tcPr', $cell)->item(0);
        if (!$pr) {
            $pr = self::element($cell, 'tcPr');
            $cell->insertBefore($pr, $cell->firstChild);
        }
        return $pr;
    }

    /** Set a direct Word paragraph property in schema order, overriding inherited styles. */
    private static function paragraphProperty(DOMXPath $xp, DOMElement $p, string $name, array $attrs): bool
    {
        $pr = $xp->query('./w:pPr', $p)->item(0);
        if (!$pr) {
            $pr = self::element($p, 'pPr');
            $p->insertBefore($pr, $p->firstChild);
        }
        $node = $xp->query('./w:' . $name, $pr)->item(0);
        $changed = false;
        if (!$node) {
            $node = self::element($p, $name);
            $order = ['pStyle','keepNext','keepLines','pageBreakBefore','framePr','widowControl','numPr','suppressLineNumbers','pBdr','shd','tabs','suppressAutoHyphens','kinsoku','wordWrap','overflowPunct','topLinePunct','autoSpaceDE','autoSpaceDN','bidi','adjustRightInd','snapToGrid','spacing','ind','contextualSpacing','mirrorIndents','suppressOverlap','jc','textDirection','textAlignment','textboxTightWrap','outlineLvl','divId','cnfStyle','rPr','sectPr','pPrChange'];
            $rank = array_search($name, $order, true);
            $before = null;
            foreach ($pr->childNodes as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === self::W) {
                    $other = array_search($child->localName, $order, true);
                    if ($other !== false && $other > $rank) {
                        $before = $child;
                        break;
                    }
                }
            }
            $pr->insertBefore($node, $before);
            $changed = true;
        }
        foreach ($attrs as $key => $value) {
            if ($node->getAttributeNS(self::W, $key) !== $value) {
                $node->setAttributeNS(self::W, 'w:' . $key, $value);
                $changed = true;
            }
        }
        return $changed;
    }

    private static function isPictureCell(DOMXPath $xp, DOMElement $cell): bool
    {
        return $xp->query('./w:p', $cell)->length === 1
            && $xp->query('.//wp:inline[.//pic:pic]', $cell)->length === 1
            && !$xp->query('.//w:t[normalize-space(.) != ""] | .//w:tab | .//w:br | .//wp:anchor | .//w:tcPr/w:vMerge | .//w:numPr', $cell)->length;
    }

    /** Single-picture cells are treated as icons, not as text-alignment hints. */
    private static function centerPictureCell(DOMXPath $xp, DOMElement $cell): bool
    {
        if (!self::isPictureCell($xp, $cell)) {
            return false;
        }
        $p = $xp->query('./w:p', $cell)->item(0);
        $changed = self::paragraphProperty($xp, $p, 'jc', ['val'=>'center']);
        $changed = self::paragraphProperty($xp, $p, 'ind', ['left'=>'0', 'right'=>'0', 'firstLine'=>'0']) || $changed;
        $changed = self::paragraphProperty($xp, $p, 'spacing', ['before'=>'0', 'after'=>'0']) || $changed;
        $inline = $xp->query('.//wp:inline', $p)->item(0);
        foreach (['distT','distB','distL','distR'] as $name) {
            if ($inline->getAttribute($name) !== '0') {
                $inline->setAttribute($name, '0');
                $changed = true;
            }
        }
        $ind = $xp->query('./w:pPr/w:ind', $p)->item(0);
        foreach (['start','end','hanging','leftChars','rightChars','startChars','endChars','firstLineChars','hangingChars'] as $attr) {
            if ($ind->hasAttributeNS(self::W, $attr)) {
                $ind->removeAttributeNS(self::W, $attr);
                $changed = true;
            }
        }
        $pr = $xp->query('./w:tcPr', $cell)->item(0);
        if (!$pr) {
            $pr = self::element($cell, 'tcPr');
            $cell->insertBefore($pr, $cell->firstChild);
        }
        $mar = $xp->query('./w:tcMar', $pr)->item(0);
        if (!$mar && !$xp->query('../../w:tblPr/w:tblCellMar', $cell)->length) {
            $mar = self::element($cell, 'tcMar');
            $before = $xp->query('./w:textDirection | ./w:tcFitText | ./w:vAlign | ./w:hideMark | ./w:headers | ./w:cellIns | ./w:cellDel | ./w:cellMerge | ./w:tcPrChange', $pr)->item(0);
            $pr->insertBefore($mar, $before);
            foreach (['top'=>0,'left'=>108,'bottom'=>0,'right'=>108] as $side => $value) {
                $m = self::element($cell, $side);
                $m->setAttributeNS(self::W, 'w:w', (string)$value);
                $m->setAttributeNS(self::W, 'w:type', 'dxa');
                $mar->appendChild($m);
            }
            $changed = true;
        }
        $align = $xp->query('./w:vAlign', $pr)->item(0);
        if (!$align) {
            $align = self::element($cell, 'vAlign');
            $before = $xp->query('./w:hideMark | ./w:headers | ./w:cellIns | ./w:cellDel | ./w:cellMerge | ./w:tcPrChange', $pr)->item(0);
            $pr->insertBefore($align, $before);
        }
        if ($align->getAttributeNS(self::W, 'val') !== 'center') {
            $align->setAttributeNS(self::W, 'w:val', 'center');
            $changed = true;
        }
        return $changed;
    }

    /** Keep short header rows with the first body row; do not invent repeating headers. */
    private static function keepHeaders(DOMXPath $xp, array $rows): bool
    {
        $headers = [];
        // The normal BookStack WYSIWYG also uses bold TD cells for table headings.
        // Recognize at most two compact, fully bold leading rows (including a title).
        foreach ($rows as $i => $row) {
            if ($i >= count($rows) - 1 || $i >= 2) {
                break;
            }
            $explicit = $xp->query('./w:trPr/w:tblHeader[not(@w:val="0" or @w:val="false" or @w:val="off")]', $row)->length > 0;
            $compact = $xp->query('./w:trPr/w:cantSplit', $row)->length > 0;
            if (!$compact || $xp->query('.//w:drawing | .//w:tbl | .//w:vMerge', $row)->length) {
                break;
            }
            $text = '';
            $bold = true;
            foreach ($xp->query('.//w:r[w:t[normalize-space(.) != ""]]', $row) as $run) {
                $text .= $run->textContent;
                if (!$xp->query('./w:rPr/w:b[not(@w:val="0" or @w:val="false" or @w:val="off")]', $run)->length) {
                    $bold = false;
                }
            }
            if (!$explicit && (!$bold || trim($text) === '' || mb_strlen($text, 'UTF-8') > 120)) {
                break;
            }
            $headers[] = $row;
        }
        if (!$headers || count($headers) >= count($rows)) {
            return false;
        }
        // Avoid tying a header to another unusually tall row or to nested tables.
        $next = $rows[count($headers)];
        if (!$xp->query('./w:trPr/w:cantSplit', $next)->length) {
            return false;
        }
        $changed = false;
        foreach ($headers as $row) {
            foreach ($xp->query('./w:tc/w:p', $row) as $p) {
                $changed = self::paragraphProperty($xp, $p, 'keepNext', ['val'=>'1']) || $changed;
            }
        }
        return $changed;
    }

    /** Split existing whitespace- or line-separated screenshot groups, never inline icons or mixed content. */
    private static function splitPictures(DOMXPath $xp, DOMElement $p): bool
    {
        if ($xp->query('./w:pPr/w:sectPr | ./w:pPr/w:numPr | ./w:pPr/w:pageBreakBefore | .//wp:anchor | .//w:t[normalize-space(translate(., " ", " ")) != ""]', $p)->length
            || $xp->query('.//wp:inline[.//pic:pic]', $p)->length < 2) {
            return false;
        }
        $style = $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
        if (!in_array($style, ['', 'Normal', 'BodyText', 'FirstParagraph'], true)) {
            return false;
        }
        $groups = [];
        $group = [];
        $large = true;
        foreach ($p->childNodes as $run) {
            if (!$run instanceof DOMElement) {
                continue;
            }
            if ($run->namespaceURI === self::W && $run->localName === 'pPr') {
                continue;
            }
            if ($run->namespaceURI !== self::W || $run->localName !== 'r') {
                return false; // Do not move bookmarks, fields or hyperlinks.
            }
            $children = $xp->query('./*[not(self::w:rPr)]', $run);
            if ($children->length !== 1) {
                return false;
            }
            $child = $children->item(0);
            // Pandoc can collapse HTML whitespace between block-sized pictures
            // into ordinary space-only runs instead of explicit soft breaks.
            // Treat both as separators, but never split adjacent unseparated
            // drawings, small icons, mixed text or structural page breaks.
            $softBreak = $child->namespaceURI === self::W && $child->localName === 'br'
                && in_array($child->getAttributeNS(self::W, 'type'), ['', 'textWrapping'], true);
            $whitespace = $child->namespaceURI === self::W && $child->localName === 't'
                && trim(str_replace("\u{00A0}", ' ', $child->textContent)) === '';
            if ($softBreak || $whitespace) {
                if (count($group) > 1) {
                    return false;
                }
                if ($group) {
                    $groups[] = $group[0];
                    $group = [];
                }
                continue;
            }
            if ($child->namespaceURI !== self::W || $child->localName !== 'drawing'
                || $xp->query('./wp:inline[.//pic:pic]/wp:extent', $child)->length !== 1) {
                return false;
            }
            $size = $xp->query('./wp:inline/wp:extent', $child)->item(0);
            $large = $large && (int) $size->getAttribute('cx') >= 3000000;
            $group[] = $run;
        }
        if (!$large || count($group) > 1 || count($groups) + count($group) < 2) {
            return false;
        }
        if ($group) {
            $groups[] = $group[0];
        }
        $pr = $xp->query('./w:pPr', $p)->item(0);
        foreach ($groups as $run) {
            $new = self::element($p, 'p');
            if ($pr) {
                $new->appendChild($pr->cloneNode(true));
            }
            $new->appendChild($run);
            $p->parentNode->insertBefore($new, $p);
        }
        $p->parentNode->removeChild($p);
        return true;
    }

    private static function spacePictures(DOMXPath $xp): bool
    {
        $changed = false;
        foreach (iterator_to_array($xp->query('/w:document/w:body/w:p[.//wp:inline]')) as $p) {
            $changed = self::splitPictures($xp, $p) || $changed;
        }
        $changed = self::compactScreenshotSeries($xp) || $changed;
        foreach ($xp->query('/w:document/w:body/w:p[count(.//wp:inline[.//pic:pic])=1 and not(.//w:t[normalize-space(.) != ""])]') as $p) {
            $style = $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
            if (!in_array($style, ['', 'Normal', 'BodyText', 'FirstParagraph', 'Figure'], true)
                || $xp->query('.//w:br | .//wp:anchor | ./w:pPr/w:pageBreakBefore | ./w:pPr/w:sectPr | ./w:pPr/w:numPr', $p)->length) {
                continue;
            }
            // Keep independent pictures out of paragraph keep-next chains. A
            // captioned figure is deliberately excluded above.
            $changed = self::paragraphProperty($xp, $p, 'keepNext', ['val'=>'0']) || $changed;
            $extent = $xp->query('.//wp:inline/wp:extent', $p)->item(0);
            if (!$extent || (int) $extent->getAttribute('cy') > 4200000) {
                continue;
            }
            $prev = $xp->query('preceding-sibling::*[1][self::w:p]', $p)->item(0);
            if (!$prev || $xp->query('.//w:drawing | .//w:br | .//w:tab | ./w:pPr/w:sectPr | ./w:pPr/w:numPr | ./w:pPr/w:pageBreakBefore', $prev)->length) {
                continue;
            }
            $prevStyle = $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $prev);
            if (!in_array($prevStyle, ['', 'Normal', 'BodyText', 'FirstParagraph'], true)) {
                continue;
            }
            $text = '';
            foreach ($xp->query('.//w:t', $prev) as $t) {
                $text .= $t->textContent;
            }
            if (trim(str_replace("\u{00A0}", ' ', $text)) !== '' && mb_strlen($text, 'UTF-8') <= 120) {
                $changed = self::paragraphProperty($xp, $prev, 'keepNext', ['val'=>'1']) || $changed;
            }
        }
        return $changed;
    }

    /** Detect standalone pictures, allowing harmless whitespace and soft breaks. */
    private static function screenshotParagraph(DOMXPath $xp, DOMElement $p): bool
    {
        return $p->namespaceURI === self::W && $p->localName === 'p'
            && in_array($xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p), ['', 'Normal', 'BodyText', 'FirstParagraph', 'Figure'], true)
            && !$xp->query('.//w:t[normalize-space(translate(., " ", " ")) != ""] | .//w:br[@w:type and @w:type != "textWrapping"] | .//w:tab | .//wp:anchor | .//w:fldChar | .//w:fldSimple | .//w:instrText | ./w:pPr/w:pageBreakBefore | ./w:pPr/w:sectPr | ./w:pPr/w:numPr', $p)->length
            && $xp->query('.//wp:inline[.//pic:pic]', $p)->length === 1
            && $xp->query('.//w:drawing', $p)->length === 1
            && (int)$xp->evaluate('string(.//wp:inline/wp:extent/@cx)', $p) >= 2000000;
    }

    /** Empty body paragraphs can separate screenshots; never consume structural breaks. */
    private static function screenshotSeparator(DOMXPath $xp, DOMElement $p): bool
    {
        return $p->namespaceURI === self::W && $p->localName === 'p'
            && in_array($xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p), ['', 'Normal', 'BodyText', 'FirstParagraph'], true)
            && !$xp->query('./w:pPr/w:sectPr | ./w:pPr/w:pageBreakBefore | ./w:pPr/w:numPr | ./w:pPr/w:pBdr | ./w:pPr/w:shd', $p)->length
            && !$xp->query('.//w:t[normalize-space(translate(., " ", " ")) != ""] | .//w:br[@w:type and @w:type != "textWrapping"] | .//w:drawing | .//w:pict | .//w:object | .//w:fldChar | .//w:fldSimple | .//w:instrText | .//w:tab | .//w:hyperlink | .//w:footnoteReference | .//w:endnoteReference | .//w:sym', $p)->length;
    }

    /** Fit consecutive standalone screenshots more compactly, not isolated diagrams. */
    private static function compactScreenshotSeries(DOMXPath $xp): bool
    {
        // Pandoc normally writes a single section, sometimes without geometry.
        $sections = $xp->query('//w:sectPr');
        if ($sections->length > 1) {
            return false;
        }
        $limit = 3000000;
        $section = $sections->item(0);
        if ($section) {
            $pageHeight = $xp->evaluate('string(w:pgSz/@w:h)', $section);
            $top = $xp->evaluate('string(w:pgMar/@w:top)', $section);
            $bottom = $xp->evaluate('string(w:pgMar/@w:bottom)', $section);
            if (preg_match('/^[0-9]+$/D', $pageHeight)
                && preg_match('/^[0-9]+$/D', $top)
                && preg_match('/^[0-9]+$/D', $bottom)) {
                $height = (int)$pageHeight - (int)$top - (int)$bottom;
                if ($height >= 5000) {
                    $limit = (int)floor($height * 0.40 * self::EMU_PER_TWIP);
                }
            }
        }
        // Detect the entire series before modifying any picture dimensions.
        // A short run of empty paragraphs is a visual separator, not a boundary.
        $series = [];
        $pictures = [];
        $separators = [];
        $pending = [];
        foreach ($xp->query('/w:document/w:body/*') as $p) {
            if (self::screenshotParagraph($xp, $p)) {
                $pictures[] = $p;
                $separators = array_merge($separators, $pending);
                $pending = [];
            } elseif ($pictures && count($pending) < 3 && self::screenshotSeparator($xp, $p)) {
                $pending[] = $p;
            } else {
                if (count($pictures) >= 2) {
                    $series[] = [$pictures, $separators];
                }
                $pictures = $separators = $pending = [];
            }
        }
        if (count($pictures) >= 2) {
            $series[] = [$pictures, $separators];
        }
        $changed = false;
        foreach ($series as [$pictures, $separators]) {
            foreach ($pictures as $p) {
                $extent = $xp->query('.//wp:inline/wp:extent', $p)->item(0);
                $transform = $xp->query('.//wp:inline//pic:spPr/a:xfrm/a:ext', $p)->item(0);
                if (!$extent || !$transform) {
                    continue;
                }
                $cx = (int)$extent->getAttribute('cx');
                $cy = (int)$extent->getAttribute('cy');
                if ($cy > $limit && $cx > 0) {
                    // A width floor can defeat the height cap for portrait images.
                    $newWidth = max(1, (int)floor($cx * $limit / $cy));
                    foreach ([$extent, $transform] as $size) {
                        $size->setAttribute('cx', (string)$newWidth);
                        $size->setAttribute('cy', (string)$limit);
                    }
                    $changed = true;
                }
                // A picture-only paragraph does not need its redundant soft
                // breaks. Leave bookmarks, relationships and explicit breaks intact.
                foreach (iterator_to_array($xp->query('.//w:br[not(@w:type) or @w:type="textWrapping"]', $p)) as $br) {
                    $br->parentNode->removeChild($br);
                    $changed = true;
                }
                $changed = self::paragraphProperty($xp, $p, 'spacing', ['before'=>'60','after'=>'60','line'=>'240','lineRule'=>'auto']) || $changed;
                $changed = self::paragraphProperty($xp, $p, 'keepNext', ['val'=>'0']) || $changed;
                $changed = self::paragraphProperty($xp, $p, 'keepLines', ['val'=>'0']) || $changed;
            }
            foreach ($separators as $p) {
                // Preserve the paragraph and any non-layout markup. A minimal
                // line height avoids spending a full body-text line per separator.
                $changed = self::paragraphProperty($xp, $p, 'spacing', ['before'=>'0','after'=>'0','line'=>'20','lineRule'=>'exact']) || $changed;
                $changed = self::paragraphProperty($xp, $p, 'keepNext', ['val'=>'0']) || $changed;
            }
        }
        return $changed;
    }

    /** Light code background and border; retain the syntax-highlighted runs. */
    private static function styleCode(DOMXPath $xp): bool
    {
        $changed = false;
        foreach ($xp->query('//w:p[w:pPr/w:pStyle[@w:val="SourceCode"]]') as $p) {
            $changed = self::paragraphProperty($xp, $p, 'shd', ['val'=>'clear','color'=>'auto','fill'=>'F5F5F5']) || $changed;
            $changed = self::paragraphProperty($xp, $p, 'pBdr', []) || $changed;
            $border = $xp->query('./w:pPr/w:pBdr', $p)->item(0);
            if (!$border->hasChildNodes()) {
                foreach (['top','left','bottom','right','between'] as $side) {
                    $line = self::element($p, $side);
                    foreach (['val'=>'single','sz'=>'4','space'=>'1','color'=>'D9D9D9'] as $key => $value) {
                        $line->setAttributeNS(self::W, 'w:' . $key, $value);
                    }
                    $border->appendChild($line);
                }
                $changed = true;
            }
        }
        return $changed;
    }

    private static function element(DOMElement $context, string $name): DOMElement
    {
        return $context->ownerDocument->createElementNS(self::W, 'w:' . $name);
    }
}
