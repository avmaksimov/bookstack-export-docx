<?php
namespace DocxExport;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use RuntimeException;

require_once __DIR__ . '/Headings.php';
require_once __DIR__ . '/Links.php';
require_once __DIR__ . '/Layout.php';

/** Rebuild HTML using an explicit element and attribute allowlist. */
final class SafeHtml
{
    private const TAGS = ['article','section','div','span','p','h1','h2','h3','h4','h5','h6','br','hr','strong','b','em','i','u','s','strike','del','ins','sub','sup','blockquote','pre','code','kbd','samp','var','ul','ol','li','dl','dt','dd','table','caption','thead','tbody','tfoot','tr','th','td','colgroup','col','a','img','figure','figcaption','details','summary','mark','small','abbr','cite','q'];
    private const DROP = ['script','style','iframe','object','embed','svg','math','template','form','input','button','select','textarea','video','audio','source','link','meta','base','noscript','head'];

    public static function fromContained(string $html, string $title, string $type, array $pages = []): string
    {
        if (strlen($html) > 48 * 1024 * 1024) {
            throw new RuntimeException('Document exceeds export size limit');
        }
        $doc = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        try {
            if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Cannot parse export HTML');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            throw new RuntimeException('Export HTML has no body');
        }
        Layout::normalize($body);
        if ($pages) {
            Links::rewrite($body, $type, $pages);
        }
        Headings::normalize($body, $type);
        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= self::node($child);
        }
        return '<!doctype html><html><head><meta charset="utf-8"><title>' . self::esc($title) . '</title></head><body>' . $output . '</body></html>';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function node(DOMNode $node, int $depth = 0): string
    {
        if ($depth > 150) {
            throw new RuntimeException('Document nesting exceeds export limit');
        }
        if ($node instanceof DOMText) {
            return self::esc($node->nodeValue ?? '');
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP, true)) {
            return '';
        }
        if ($tag === 'img') {
            $src = self::raster($node->getAttribute('src'));
            if ($src === null) {
                return '<span>' . self::esc($node->getAttribute('alt') ?: '[Image omitted]') . '</span>';
            }
            $attrs = ' src="' . self::esc($src) . '" alt="' . self::esc($node->getAttribute('alt')) . '"';
            foreach (['width','height'] as $name) {
                $value = $node->getAttribute($name);
                if (preg_match('/^[1-9][0-9]{0,3}$/D', $value)) {
                    $attrs .= ' ' . $name . '="' . $value . '"';
                }
            }
            return '<img' . $attrs . '>';
        }
        $children = '';
        foreach ($node->childNodes as $child) {
            $children .= self::node($child, $depth + 1);
        }
        if (!in_array($tag, self::TAGS, true)) {
            return $children;
        }
        $attrs = '';
        foreach (['id','class','title','dir','lang'] as $name) {
            if ($node->hasAttribute($name)) {
                $attrs .= ' ' . $name . '="' . self::esc($node->getAttribute($name)) . '"';
            }
        }
        foreach (['colspan','rowspan','span','start','value'] as $name) {
            if ($node->hasAttribute($name) && preg_match('/^[0-9]{1,4}$/D', $node->getAttribute($name))) {
                $attrs .= ' ' . $name . '="' . $node->getAttribute($name) . '"';
            }
        }
        if (in_array($tag, ['td', 'th'], true)) {
            $alignment = strtolower(trim($node->getAttribute('align')));
            foreach (['left', 'center', 'right'] as $value) {
                if (in_array('align-' . $value, preg_split('/\s+/', trim($node->getAttribute('class'))), true)) {
                    $alignment = $value;
                    break;
                }
            }
            // The HTML reader otherwise inherits alignment from the column's
            // first cell. An unaligned TD is left-aligned in BookStack.
            if (!in_array($alignment, ['left', 'center', 'right', 'justify'], true)) {
                $alignment = $tag === 'th' ? 'center' : 'left';
            }
            // Recognize only the bounded text-align property, never arbitrary CSS.
            foreach (explode(';', $node->getAttribute('style')) as $declaration) {
                if (preg_match('/^\s*text-align\s*:\s*(left|center|right)\s*$/iD', $declaration, $m)) {
                    $alignment = strtolower($m[1]);
                }
            }
            $attrs .= ' align="' . ($alignment === 'justify' ? 'left' : $alignment) . '"';
        }
        // Only a validated numeric column width may survive CSS sanitization.
        if ($tag === 'col' && preg_match('/^width:(?:100\.000000|[0-9]{1,2}\.[0-9]{6})%$/D', $node->getAttribute('style'))) {
            $attrs .= ' style="' . $node->getAttribute('style') . '"';
        }
        if ($tag === 'a' && $node->getElementsByTagName('img')->length === 0) {
            // Do not export the clickable wrapper around an image.
            $href = trim($node->getAttribute('href'));
            if (preg_match('~^(https?://|mailto:|#)~i', $href) && !preg_match('/[\x00-\x1f\x7f]/', $href)) {
                $attrs .= ' href="' . self::esc($href) . '"';
            }
        }
        if ($tag === 'details') {
            $attrs .= ' open';
        }
        if (in_array($tag, ['br','hr','col'], true)) {
            return '<' . $tag . $attrs . '>';
        }
        return '<' . $tag . $attrs . '>' . $children . '</' . $tag . '>';
    }

    private static function raster(string $source): ?string
    {
        if (!preg_match('~^data:image/(png|jpe?g|gif|webp|avif);base64,([A-Za-z0-9+/=\r\n]+)$~iD', $source, $matches)) {
            return null;
        }
        $data = base64_decode($matches[2], true);
        if ($data === false || strlen($data) > 12 * 1024 * 1024) {
            return null;
        }
        $info = @getimagesizefromstring($data);
        if (!$info || ($info[0] * $info[1]) > 40000000 || !in_array($info['mime'], ['image/png','image/jpeg','image/gif','image/webp','image/avif'], true)) {
            return null;
        }
        return 'data:' . $info['mime'] . ';base64,' . base64_encode($data);
    }
}
