<?php
namespace DocxExport;

use RuntimeException;

/** Extract only raster images already validated and normalized by SafeHtml. */
final class Media
{
    /** @return array{html:string, references:int, unique:int, bytes:int} */
    public static function prepare(string $html, string $dir): array
    {
        $media = $dir . '/media';
        if (!mkdir($media, 0700)) {
            throw new RuntimeException('Cannot create export media directory');
        }
        $references = $unique = $bytes = 0;
        $result = preg_replace_callback(
            '~(<img src=")data:image/(png|jpeg|gif|webp);base64,([A-Za-z0-9+/=]++)(")~',
            static function (array $m) use ($media, &$references, &$unique, &$bytes): string {
                $data = base64_decode($m[3], true);
                if ($data === false || $data === '' || strlen($data) > 12 * 1024 * 1024) {
                    throw new RuntimeException('Invalid export image');
                }
                $name = hash('sha256', $data) . '.' . $m[2];
                $file = $media . '/' . $name;
                if (!is_file($file)) {
                    if (file_put_contents($file, $data) !== strlen($data) || !chmod($file, 0600)) {
                        throw new RuntimeException('Cannot write export image');
                    }
                    $unique++;
                    $bytes += strlen($data);
                }
                $references++;
                return $m[1] . 'media/' . $name . $m[4];
            },
            $html
        );
        if ($result === null || str_contains($result, '<img src="data:')) {
            throw new RuntimeException('Cannot extract export images');
        }
        return ['html' => $result, 'references' => $references, 'unique' => $unique, 'bytes' => $bytes];
    }

    /** Clean only this request's private directory, never follow symlinks. */
    public static function cleanup(string $dir): void
    {
        $media = $dir . '/media';
        if (is_dir($media) && !is_link($media)) {
            foreach (glob($media . '/*') ?: [] as $file) {
                if (is_file($file) || is_link($file)) {
                    @unlink($file);
                }
            }
            @rmdir($media);
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}
