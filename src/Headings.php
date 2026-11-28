<?php
namespace DocxExport;

use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

/** Normalize the native BookStack export hierarchy for a standalone document. */
final class Headings
{
    public static function normalize(DOMElement $body, string $type): void
    {
        // The native export layout wraps the entire exported entity in page-content.
        $content = null;
        foreach ($body->childNodes as $child) {
            if ($child instanceof DOMElement && self::hasClass($child, 'page-content')) {
                $content = $child;
                break;
            }
        }
        if (!$content) {
            throw new RuntimeException('Unrecognized BookStack export layout');
        }

        if ($type === 'page') {
            // page-display.blade.php wraps the name and the rendered page in a div.
            foreach ($content->childNodes as $wrapper) {
                if (!$wrapper instanceof DOMElement) {
                    continue;
                }
                foreach ($wrapper->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->tagName === 'h1'
                        && $child->getAttribute('id') === 'bkmrk-page-title') {
                        self::removeTitle($child);
                        self::shift($content, -1);
                        return;
                    }
                }
            }
            throw new RuntimeException('Unrecognized BookStack page title');
        }
        if (!in_array($type, ['book', 'chapter'], true)) {
            throw new RuntimeException('Unknown export entity type');
        }

        // The book/chapter name is the first direct H1 in the export content.
        $title = null;
        foreach ($content->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'h1') {
                $title = $child;
                break;
            }
        }
        if (!$title) {
            throw new RuntimeException('Unrecognized BookStack entity title');
        }
        self::removeTitle($title);

        // The native book/chapter contents menu is a direct UL before the
        // first item boundary. Replace it with Pandoc's Word TOC; never
        // remove lists inside descriptions or page content.
        foreach (iterator_to_array($content->childNodes) as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->tagName === 'div' && self::hasClass($child, 'page-break')) {
                break;
            }
            if ($child->tagName === 'ul' && self::hasClass($child, 'contents')) {
                $content->removeChild($child);
                break;
            }
        }

        // Native item templates emit a page-break, optionally a chapter-hint,
        // then an H1 with the page/chapter ID. Only direct siblings can be
        // structural item titles; ordinary headings inside page HTML are not.
        $offset = -1; // Description of the exported entity.
        $boundary = false;
        $chapterHint = false;
        // Snapshot because replacing a node mutates the live DOMNodeList.
        foreach (iterator_to_array($content->childNodes) as $child) {
            if (!$child instanceof DOMElement) {
                if (trim($child->textContent) !== '') {
                    $boundary = $chapterHint = false;
                }
                continue;
            }
            if ($child->tagName === 'div' && self::hasClass($child, 'page-break')) {
                $boundary = true;
                $chapterHint = false;
                continue;
            }
            if ($boundary && $type === 'book' && $child->tagName === 'div'
                && self::hasClass($child, 'chapter-hint')) {
                $chapterHint = true;
                continue;
            }
            $id = $child->getAttribute('id');
            if ($boundary && $child->tagName === 'h1') {
                if ($type === 'book' && !$chapterHint && preg_match('/^chapter-[0-9]+$/D', $id)) {
                    $offset = 0;
                    $boundary = false;
                    continue; // Chapter name stays Heading 1.
                }
                if (preg_match('/^page-[0-9]+$/D', $id)) {
                    $level = ($type === 'book' && $chapterHint) ? 2 : 1;
                    self::rename($child, 'h' . $level);
                    $offset = $level - 1;
                    $boundary = $chapterHint = false;
                    continue;
                }
            }
            $boundary = $chapterHint = false;
            self::shift($child, $offset);
        }
    }

    private static function hasClass(DOMElement $node, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim($node->getAttribute('class'))), true);
    }

    private static function removeTitle(DOMElement $title): void
    {
        // Pandoc already generates a Title paragraph from HTML <title>.
        // Preserve the original bookmark only if a link actually targets it.
        $id = $title->getAttribute('id');
        if ($id === 'bkmrk-page-title') {
            $xpath = new DOMXPath($title->ownerDocument);
            if ($xpath->query('//a[@href="#bkmrk-page-title"]')->length > 0) {
                $anchor = $title->ownerDocument->createElement('span');
                $anchor->setAttribute('id', $id);
                $title->parentNode->replaceChild($anchor, $title);
                return;
            }
        }
        $title->parentNode->removeChild($title);
    }

    private static function shift(DOMNode $node, int $offset, int $depth = 0): void
    {
        if ($depth > 150) {
            throw new RuntimeException('Document nesting exceeds export limit');
        }
        if (!$node instanceof DOMElement) {
            return;
        }
        if (preg_match('/^h([1-6])$/D', $node->tagName, $match)) {
            // BookStack editor headings start at H2. Treat custom H1 as a
            // large heading too, and cap levels at the HTML H6 limit.
            $level = min(6, max(2, (int) $match[1]) + $offset);
            $node = self::rename($node, 'h' . $level);
        }
        foreach (iterator_to_array($node->childNodes) as $child) {
            self::shift($child, $offset, $depth + 1);
        }
    }

    private static function rename(DOMElement $node, string $tag): DOMElement
    {
        if ($node->tagName === $tag) {
            return $node;
        }
        $replacement = $node->ownerDocument->createElement($tag);
        foreach ($node->attributes as $attribute) {
            $replacement->setAttribute($attribute->name, $attribute->value);
        }
        while ($node->firstChild) {
            $replacement->appendChild($node->firstChild);
        }
        $node->parentNode->replaceChild($replacement, $node);
        return $replacement;
    }
}
