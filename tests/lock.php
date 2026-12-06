<?php
require __DIR__ . '/../src/ExportLock.php';

use DocxExport\ExportLock;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function reject(callable $attempt, string $message): void {
    try {
        $handle = $attempt();
    } catch (RuntimeException $e) {
        return;
    }
    if (is_resource($handle)) fclose($handle);
    throw new RuntimeException($message);
}
function lockDir(string $root, string $instance): string {
    return $root . '/bs-docx-lock-' . hash('sha256', $instance);
}
$root = sys_get_temp_dir() . '/bs-docx-lock-test-' . bin2hex(random_bytes(12));
check(mkdir($root, 0700), 'Create test directory');
$handles = [];
try {
    $a = $handles[] = ExportLock::open($root, '/app/instance-a');
    $b = $handles[] = ExportLock::open($root, '/app/instance-a');
    $c = $handles[] = ExportLock::open($root, '/app/instance-b');
    $dir = lockDir($root, '/app/instance-a');
    $path = $dir . '/export.lock';
    clearstatcache();
    check((fileperms($dir) & 0777) === 0700 && (fileperms($path) & 0777) === 0600, 'Private lock permissions');
    check(fstat($a)['ino'] === fstat($b)['ino'], 'Same installation opens the same lock');
    check(flock($a, LOCK_EX | LOCK_NB), 'Acquire first lock');
    check(!flock($b, LOCK_EX | LOCK_NB), 'Concurrent export rejected');
    check(flock($c, LOCK_EX | LOCK_NB), 'Different installation has independent lock');

    $childCode = 'require $argv[1]; $f = DocxExport\\ExportLock::open($argv[2], $argv[3]); exit(flock($f, LOCK_EX | LOCK_NB) ? 1 : 0);';
    $child = proc_open([PHP_BINARY, '-r', $childCode, __DIR__ . '/../src/ExportLock.php', $root, '/app/instance-a'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    check(is_resource($child), 'Start independent PHP worker');
    fclose($pipes[0]);
    stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    check(proc_close($child) === 0 && $stderr === '', 'Separate PHP worker blocked: '.$stderr);
    check(flock($a, LOCK_UN), 'Release first lock');
    check(flock($b, LOCK_EX | LOCK_NB), 'Next export can acquire lock');
    check(is_file($path), 'Lock file is retained');

    $badDir = lockDir($root, 'public');
    check(mkdir($badDir, 0700) && chmod($badDir, 0755), 'Create unsafe directory fixture');
    reject(fn() => ExportLock::open($root, 'public'), 'Public lock directory accepted');
    check(symlink($dir, lockDir($root, 'symlink-dir')), 'Create directory symlink fixture');
    reject(fn() => ExportLock::open($root, 'symlink-dir'), 'Symlink lock directory accepted');
    $badFileDir = lockDir($root, 'symlink-file');
    check(mkdir($badFileDir, 0700), 'Create lock file fixture directory');
    $sentinel = $root . '/sentinel';
    check(file_put_contents($sentinel, 'unchanged') === 9, 'Create sentinel');
    check(symlink($sentinel, $badFileDir . '/export.lock'), 'Create lock symlink fixture');
    reject(fn() => ExportLock::open($root, 'symlink-file'), 'Symlink lock file accepted');
    check(unlink($badFileDir . '/export.lock') && link($sentinel, $badFileDir . '/export.lock'), 'Create lock hardlink fixture');
    reject(fn() => ExportLock::open($root, 'symlink-file'), 'Hardlinked lock file accepted');
    check(file_get_contents($sentinel) === 'unchanged', 'Sentinel unchanged');
    echo "Private export lock, independent workers and unsafe path rejection: OK\n";
} finally {
    foreach ($handles as $handle) { flock($handle, LOCK_UN); fclose($handle); }
    // Only the disposable test fixtures are removed. Never unlink a live production lock.
    foreach (glob($root . '/*') ?: [] as $item) {
        if (is_link($item) || is_file($item)) { unlink($item); continue; }
        foreach (glob($item . '/*') ?: [] as $file) unlink($file);
        rmdir($item);
    }
    rmdir($root);
}
