<?php
namespace DocxExport;

use RuntimeException;

/** A local filesystem lock shared by PHP workers of the same installation. */
final class ExportLock
{
    /** @return resource An open handle; the caller owns flock() and fclose(). */
    public static function open(string $tempDir, string $instance)
    {
        $dir = rtrim($tempDir, '/\\') . '/bs-docx-lock-' . hash('sha256', $instance);
        // mkdir is atomic. Another worker may create the directory first.
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        clearstatcache(true, $dir);
        $info = @lstat($dir);
        // Never follow a symlink or use a directory accessible to other users.
        if ($info === false || ($info['mode'] & 0170777) !== 0040700
            || !is_writable($dir) || !is_executable($dir)
            || (function_exists('posix_geteuid') && $info['uid'] !== posix_geteuid())) {
            throw new RuntimeException('Cannot use private export lock directory');
        }
        $path = $dir . '/export.lock';
        clearstatcache(true, $path);
        $existing = @lstat($path);
        if ($existing !== false && !self::validFile($existing, $info['uid'])) {
            throw new RuntimeException('Invalid export lock file');
        }
        // The parent is private; never truncate or unlink the lock file.
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open export lock');
        }
        $opened = fstat($handle);
        clearstatcache(true, $path);
        $current = @lstat($path);
        if ($opened === false || $current === false || !self::validFile($opened, $info['uid'])
            || !self::validFile($current, $info['uid']) || $opened['ino'] !== $current['ino']
            || $opened['dev'] !== $current['dev']) {
            fclose($handle);
            throw new RuntimeException('Invalid export lock handle');
        }
        if (($current['mode'] & 0777) !== 0600 && !@chmod($path, 0600)) {
            fclose($handle);
            throw new RuntimeException('Cannot secure export lock file');
        }
        return $handle;
    }

    private static function validFile(array $info, int $owner): bool
    {
        return ($info['mode'] & 0170000) === 0100000 && $info['uid'] === $owner
            && $info['nlink'] === 1;
    }
}
