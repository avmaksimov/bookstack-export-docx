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
        $normalized = [];
        $result = preg_replace_callback(
            '~(<img src=")data:image/(png|jpeg|gif|webp|avif);base64,([A-Za-z0-9+/=]++)(")~',
            static function (array $m) use ($media, &$references, &$unique, &$bytes, &$normalized): string {
                $data = base64_decode($m[3], true);
                if ($data === false || $data === '' || strlen($data) > 12 * 1024 * 1024) {
                    throw new RuntimeException('Invalid export image');
                }
                $sourceName = hash('sha256', $data) . '.' . $m[2];
                if (isset($normalized[$sourceName])) {
                    $references++;
                    return $m[1] . 'media/' . $normalized[$sourceName] . $m[4];
                }
                if (in_array($m[2], ['webp', 'avif'], true)) {
                    // Normalize modern formats before Pandoc, never embed them as
                    // unsupported Office media. Decode identical sources only once.
                    $data = self::toPng($data, $m[2], $media);
                    $name = hash('sha256', $data) . '.png';
                } else {
                    $name = $sourceName;
                }
                $file = $media . '/' . $name;
                if (!is_file($file)) {
                    if ($bytes + strlen($data) > 64 * 1024 * 1024) {
                        throw new RuntimeException('Export media exceeds total size limit');
                    }
                    if (file_put_contents($file, $data) !== strlen($data) || !chmod($file, 0600)) {
                        throw new RuntimeException('Cannot write export image');
                    }
                    $unique++;
                    $bytes += strlen($data);
                }
                $normalized[$sourceName] = $name;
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

    /** Convert a validated WebP/AVIF raster to a single PNG, retaining alpha. */
    private static function toPng(string $data, string $format, string $media): string
    {
        $info = @getimagesizefromstring($data);
        if (!$info || $info['mime'] !== 'image/' . $format || $info[0] < 1 || $info[1] < 1
            || $info[0] * $info[1] > 40000000) {
            throw new RuntimeException('Invalid image for PNG conversion');
        }
        if (!function_exists('gd_info') || !function_exists('imagecreatefromstring')
            || !(gd_info()[$format === 'avif' ? 'AVIF Support' : 'WebP Support'] ?? false)) {
            throw new RuntimeException('GD does not support export image format');
        }
        $image = @imagecreatefromstring($data);
        if ($image === false) {
            throw new RuntimeException('Cannot decode export image');
        }
        $tmp = tempnam($media, 'convert-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot create temporary PNG');
        }
        try {
            if (!imagealphablending($image, false) || !imagesavealpha($image, true)
                || !@imagepng($image, $tmp, 6)) {
                throw new RuntimeException('Cannot encode export PNG');
            }
            clearstatcache(true, $tmp);
            $size = filesize($tmp);
            if (!$size || $size > 12 * 1024 * 1024) {
                throw new RuntimeException('Converted PNG exceeds export image size limit');
            }
            $png = file_get_contents($tmp);
            if ($png === false || strlen($png) !== $size || !str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
                throw new RuntimeException('Cannot read export PNG');
            }
            return $png;
        } finally {
            unset($image);
            @unlink($tmp);
        }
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
