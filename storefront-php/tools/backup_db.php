<?php
declare(strict_types=1);

// FIX2: daily database backup, for cron: php tools/backup_db.php [folder]
// Writes a gzip SQL dump of the shop database to /home2/pimfi131/backups/pratyangi-testing/ (outside the web root) and deletes dumps
// older than 14 days. Prints the file name and size only, never a password or data. Restore: gunzip -c <file> | mysql <shop db>.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$dir = rtrim($argv[1] ?? '/home2/pimfi131/backups/pratyangi-testing', '/\\');
$web = realpath(dirname(__DIR__) . '/public');
$real = realpath($dir) ?: $dir;
if ($web !== false && str_starts_with(str_replace('\\', '/', $real) . '/', str_replace('\\', '/', $web) . '/')) {
    fwrite(STDERR, "refusing: the backup folder is inside the web root\n");
    exit(2);
}
try {
    $config = Pratyangi\Config::load();
    $file = Pratyangi\Support\Backup::dump(Pratyangi\Db::connect($config), $dir, time());
    $gone = Pratyangi\Support\Backup::prune($dir, time());
    echo 'backup: ' . basename($file) . ' (' . round(filesize($file) / 1024) . " KB), old dumps deleted: $gone\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'backup failed: ' . get_class($e) . "\n"); // no message: a PDO error may name the user or host
    exit(1);
}
