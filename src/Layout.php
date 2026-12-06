<?php
namespace DocxExport;

use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/** Normalize supported layout hints without passing arbitrary source CSS to Pandoc. */
final class Layout
{
    public static function normalize(DOMElement $body): void
    {
        $xp = new DOMXPath($body->ownerDocument);
        $editors = $xp->query('.//div[contains(concat(" ", normalize-space(@class), " "), " cm-editor ")]', $body);
        foreach ($editors as $editor) {
            self::codeMirror($editor);
        }
        foreach ($xp->query('.//table', $body) as $table) {
            self::table($table, $xp);
        }
    }

    private static function hasClass(DOMElement $node, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim($node->getAttribute('class'))), true);
    }

    private static function childWithClass(DOMElement $node, string $class): ?DOMElement
    {
        $found = null;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'div' && self::hasClass($child, $class)) {
                if ($found !== null) {
                    return null;
                }
                $found = $child;
            }
        }
        return $found;
    }

    /** Read actual code lines, not the editor's gutters, cursor or selection layers. */
    private static function codeMirror(DOMElement $editor): void
    {
        $scroller = self::childWithClass($editor, 'cm-scroller');
        $content = $scroller ? self::childWithClass($scroller, 'cm-content') : null;
        if (!$content) {
            return;
        }
        $lines = [];
        foreach ($content->childNodes as $line) {
            if ($line instanceof DOMText && trim($line->nodeValue) === '') {
                continue;
            }
            if (!$line instanceof DOMElement || $line->tagName !== 'div' || !self::hasClass($line, 'cm-line')) {
                return; // Do not discard unfamiliar or partially represented content.
            }
            $text = self::lineText($line);
            if ($text === null) {
                return;
            }
            $lines[] = $text;
        }
        if (!$lines) {
            return;
        }
        $doc = $editor->ownerDocument;
        $pre = $doc->createElement('pre');
        $code = $doc->createElement('code');
        if ($editor->hasAttribute('id')) {
            $pre->setAttribute('id', $editor->getAttribute('id'));
        }
        // Only retain an explicitly declared language; never guess from code text.
        foreach ([$editor, $scroller, $content] as $source) {
            $language = $source->getAttribute('data-language');
            if ($language === '' && preg_match('/(?:^|\s)language-([a-zA-Z0-9_+-]{1,32})(?:\s|$)/D', $source->getAttribute('class'), $match)) {
                $language = $match[1];
            }
            if (preg_match('/^[a-zA-Z0-9_+-]{1,32}$/D', $language)) {
                $code->setAttribute('class', 'language-' . $language);
                break;
            }
        }
        $code->appendChild($doc->createTextNode(implode("\n", $lines)));
        $pre->appendChild($code);
        $editor->parentNode->replaceChild($pre, $editor);
    }

    private static function lineText(DOMNode $node, int $depth = 0): ?string
    {
        if ($depth > 150) {
            return null;
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->nodeValue;
            } elseif ($child instanceof DOMElement && $child->tagName === 'span') {
                $part = self::lineText($child, $depth + 1);
                if ($part === null) {
                    return null;
                }
                $text .= $part;
            } elseif ($child instanceof DOMElement && $child->tagName === 'br' && $node->childNodes->length === 1) {
                // CodeMirror represents an empty line with a single BR.
                continue;
            } else {
                return null;
            }
        }
        return $text;
    }

    /** A width is a bounded positive decimal, in percent or pixels only. */
    private static function width(DOMElement $node): ?array
    {
        $value = null;
        foreach (explode(';', $node->getAttribute('style')) as $declaration) {
            if (preg_match('/^\s*width\s*:\s*(.*?)\s*$/iD', $declaration, $m)) {
                $value = $m[1];
            }
        }
        if ($value === null) {
            $value = trim($node->getAttribute('width'));
            if (preg_match('/^[0-9]{1,5}$/D', $value)) {
                $value .= 'px';
            }
        }
        if (!preg_match('/^([0-9]{1,5}(?:\.[0-9]{1,6})?)(%|px)$/iD', $value, $m)) {
            return null;
        }
        $number = (float) $m[1];
        $unit = strtolower($m[2]);
        return $number > 0 && $number <= ($unit === '%' ? 100 : 10000) ? [$number, $unit] : null;
    }

    private static function table(DOMElement $table, DOMXPath $xp): void
    {
        $cols = iterator_to_array($xp->query('./colgroup/col | ./col', $table));
        if (!$cols) {
            return;
        }
        $widths = [];
        $unit = null;
        $sum = 0.0;
        $valid = true;
        foreach ($cols as $col) {
            $width = self::width($col);
            // Remove all source widths, including partial or unsupported sets.
            $col->removeAttribute('style');
            $col->removeAttribute('width');
            $span = $col->hasAttribute('span') ? $col->getAttribute('span') : '1';
            if (!$width || ($unit !== null && $width[1] !== $unit) || $span !== '1') {
                $valid = false;
                continue;
            }
            $unit = $width[1];
            $widths[] = $width[0];
            $sum += $width[0];
        }
        if (!$valid || $sum <= 0) {
            return;
        }
        $tableWidth = self::width($table);
        $target = $tableWidth && $tableWidth[1] === '%' ? $tableWidth[0] : 100.0;
        // Pandoc's DOCX writer uses the sum of column fractions for table width.
        // Normalize complete sets; pixel widths become relative proportions.
        $values = [];
        foreach ($widths as $width) {
            $value = floor($width / $sum * $target * 1000000) / 1000000;
            if ($value < 0.000001) {
                return;
            }
            $values[] = $value;
        }
        foreach ($cols as $i => $col) {
            $col->setAttribute('style', 'width:' . number_format($values[$i], 6, '.', '') . '%');
        }
    }
}
