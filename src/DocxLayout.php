<?php
namespace DocxExport;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/** Adjust the generated Word table geometry without changing embedded media. */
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
            foreach ($xp->query('./w:tr', $table) as $row) {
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
                        foreach (['left', 'right'] as $side) {
                            $m = self::element($cell, $side);
                            $m->setAttributeNS(self::W, 'w:w', '40');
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
        }
        return $changed;
    }

    private static function element(DOMElement $context, string $name): DOMElement
    {
        return $context->ownerDocument->createElementNS(self::W, 'w:' . $name);
    }
}
