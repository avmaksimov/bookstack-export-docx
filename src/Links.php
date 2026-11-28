<?php
namespace DocxExport;

use DOMElement;
use DOMNode;
use RuntimeException;

/** Resolve links exclusively against pages present in the native export. */
final class Links
{
    /** @param array<int, array{url:string, permalink:string}> $pages */
    public static function rewrite(DOMElement $body, string $type, array $pages): void
    {
        $content = null;
        foreach ($body->childNodes as $child) {
            if ($child instanceof DOMElement && self::hasClass($child, 'page-content')) {
                $content = $child;
                break;
            }
        }
        if (!$content) return; // Headings validates the layout.

        // Only boundaries emitted by BookStack's native export templates count.
        $scopes = [];
        if ($type === 'page') {
            $id = array_key_first($pages);
            foreach ($content->childNodes as $wrapper) {
                if (!$wrapper instanceof DOMElement) continue;
                foreach ($wrapper->childNodes as $node) {
                    if ($node instanceof DOMElement && $node->tagName === 'h1' && $node->getAttribute('id') === 'bkmrk-page-title') {
                        $scopes[$id] = ['top' => 'bkmrk-page-title', 'nodes' => array_values(array_filter(iterator_to_array($wrapper->childNodes), fn($n) => !$n->isSameNode($node)))];
                        break 2;
                    }
                }
            }
        } else {
            $current = null;
            $boundary = false;
            foreach ($content->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    if (trim($node->textContent) !== '') $boundary = false;
                    continue;
                }
                if ($node->tagName === 'div' && self::hasClass($node, 'page-break')) {
                    $current = null;
                    $boundary = true;
                    continue;
                }
                if ($boundary && $node->tagName === 'div' && self::hasClass($node, 'chapter-hint')) continue;
                if ($boundary && $node->tagName === 'h1' && preg_match('/^page-([0-9]+)$/D', $node->getAttribute('id'), $m)) {
                    $current = (int) $m[1];
                    $scopes[$current] = ['top' => $node->getAttribute('id'), 'nodes' => []];
                    $boundary = false;
                    continue;
                }
                $boundary = false;
                if ($current !== null) $scopes[$current]['nodes'][] = $node;
            }
        }

        $aliases = [];
        $targets = [];
        $links = [];
        // First pass: unique, short ASCII bookmarks. Do not rely on heading text.
        foreach ($scopes as $id => $scope) {
            $targets[$id] = ['' => $scope['top'], 'bkmrk-page-title' => $scope['top']];
            foreach (['url', 'permalink'] as $kind) {
                $key = self::urlKey($pages[$id][$kind] ?? '');
                if ($key !== null) $aliases[$key] = $id;
            }
            $links[$id] = [];
            $index = 0;
            foreach ($scope['nodes'] as $node) {
                self::collect($node, $id, $index, $targets[$id], $links[$id]);
            }
        }

        // Second pass: resolve links only if their exact target is present.
        foreach ($links as $source => $items) {
            foreach ($items as $link) {
                $href = trim($link->getAttribute('href'));
                if ($href === '' || preg_match('/[\x00-\x1f\x7f]/', $href) || $link->getElementsByTagName('img')->length > 0) continue;
                if (str_starts_with($href, '#')) {
                    $target = $source;
                    $fragment = substr($href, 1);
                } else {
                    $parts = parse_url($href);
                    $key = self::urlKey($href);
                    if ($key === null || !array_key_exists($key, $aliases)) continue;
                    $target = $aliases[$key];
                    $fragment = $parts['fragment'] ?? '';
                }
                $anchor = $targets[$target][$fragment] ?? $targets[$target][rawurldecode($fragment)] ?? null;
                if ($anchor !== null) {
                    if (is_array($anchor)) {
                        [$name, $paragraph] = $anchor;
                        if ($paragraph->getAttribute('id') === $name) {
                            $span = $paragraph->ownerDocument->createElement('span');
                            $span->setAttribute('id', $name);
                            $paragraph->removeAttribute('id');
                            $paragraph->insertBefore($span, $paragraph->firstChild);
                        }
                        $anchor = $name;
                    }
                    $link->setAttribute('href', '#' . $anchor);
                } elseif (str_starts_with($href, '#') && isset($pages[$source]['url'])) {
                    // Do not create dead or ambiguous Word links for unsupported targets.
                    $link->setAttribute('href', $pages[$source]['url'] . $href);
                }
            }
        }
    }

    private static function collect(DOMNode $node, int $page, int &$index, array &$targets, array &$links, int $depth = 0): void
    {
        if ($depth > 150) throw new RuntimeException('Document nesting exceeds export limit');
        if (!$node instanceof DOMElement) return;
        if (in_array($node->tagName, ['script','style','iframe','object','embed','svg','math','template','form','input','button','select','textarea','video','audio','source','link','meta','base','noscript','head'], true)) return;
        if ($node->tagName === 'a' && $node->hasAttribute('href')) $links[] = $node;
        $children = iterator_to_array($node->childNodes);
        $old = $node->getAttribute('id');
        if ($old !== '') {
            $new = 'bs_p' . $page . '_' . (++$index);
            $node->setAttribute('id', $new);
            if (preg_match('/^h[1-6]$/D', $node->tagName) || in_array($node->tagName, ['div','span'], true)) {
                $targets[$old] ??= $new;
            } elseif ($node->tagName === 'p') {
                // Pandoc does not retain paragraph IDs in DOCX, but retains span IDs.
                $targets[$old] ??= [$new, $node];
            }
        }
        foreach ($children as $child) self::collect($child, $page, $index, $targets, $links, $depth + 1);
    }

    private static function hasClass(DOMElement $node, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim($node->getAttribute('class'))), true);
    }

    /** Exact scheme/host/port/path match; ignore only a trailing slash and fragment. */
    private static function urlKey(string $url): ?string
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url)) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])) return null;
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) return null;
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = rtrim($parts['path'] ?? '/', '/');
        // Normalize percent encoding within segments, never across path separators.
        $path = implode('/', array_map(fn($s) => rawurlencode(rawurldecode($s)), explode('/', $path)));
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port . $path;
    }
}
