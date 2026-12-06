<?php
namespace DocxExport;

final class Converter
{
    /** $externalMedia=false is retained for standalone legacy regression fixtures. */
    public static function arguments(string $binary, string $input, string $output, string $type, bool $externalMedia = false, int $heapMiB = 512): array
    {
        $args = [$binary, '--sandbox', '--from=html', '--to=docx', '--output=' . $output];
        if ($externalMedia) {
            $args[] = '--lua-filter=' . __DIR__ . '/media.lua';
        }
        if ($type !== 'page') {
            // Native, updateable Word TOC; no visible heading or locale-specific text.
            array_push($args, '--toc', '--toc-depth=6', '--metadata=toc-title=');
        }
        $args[] = $input;
        // GHC heap limit, not a hard limit on the entire process RSS.
        array_push($args, '+RTS', '-M' . $heapMiB . 'M', '-RTS');
        return $args;
    }
}
