<?php
namespace DocxExport;

final class Converter
{
    public static function arguments(string $binary, string $input, string $output, string $type): array
    {
        $args = [$binary, '--sandbox', '--from=html', '--to=docx', '--output=' . $output];
        if ($type !== 'page') {
            // Native, updateable Word TOC; no visible heading or locale-specific text.
            array_push($args, '--toc', '--toc-depth=6', '--metadata=toc-title=');
        }
        $args[] = $input;
        return $args;
    }
}
