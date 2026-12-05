<?php
declare(strict_types=1);

namespace Pratyangi\Support;

/**
 * FIX2: a gzip SQL dump of the shop database through PDO (no mysqldump, no password on a command line), and the 14-day clean-up.
 * The schema has no binary columns, so every value is written as NULL, a number or a quoted string.
 */
final class Backup
{
    public const KEEP_DAYS = 14;
    private const PREFIX = 'shop-';

    /** Writes <dir>/shop-<UTC time>.sql.gz (via a .part file, so a failed run never leaves a half dump that looks whole). Returns the path. */
    public static function dump(\PDO $pdo, string $dir, int $now): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new \RuntimeException('cannot create the backup folder');
        }
        $file = $dir . '/' . self::PREFIX . gmdate('Ymd-His', $now) . '.sql.gz';
        $part = $file . '.part';
        $gz = gzopen($part, 'wb6');
        if ($gz === false) {
            throw new \RuntimeException('cannot write the backup file');
        }
        try {
            gzwrite($gz, "-- Pratyangi shop backup " . gmdate('c', $now) . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_NUM);
            foreach ($tables as [$table]) {
                $q = '`' . str_replace('`', '``', (string) $table) . '`';
                $create = $pdo->query('SHOW CREATE TABLE ' . $q)->fetch(\PDO::FETCH_NUM)[1];
                gzwrite($gz, "\nDROP TABLE IF EXISTS $q;\n$create;\n");
                $rows = $pdo->query('SELECT * FROM ' . $q);
                $batch = [];
                while (($row = $rows->fetch(\PDO::FETCH_NUM)) !== false) {
                    $batch[] = '(' . implode(',', array_map(static fn (mixed $v): string => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : (string) $pdo->quote((string) $v)), $row)) . ')';
                    if (count($batch) === 200) {
                        gzwrite($gz, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    gzwrite($gz, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
                }
            }
            gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n-- end of backup\n");
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($part);
            throw $e;
        }
        gzclose($gz);
        if (!@rename($part, $file)) {
            @unlink($part);
            throw new \RuntimeException('cannot finish the backup file');
        }
        @chmod($file, 0600);
        return $file;
    }

    /** Deletes this tool's dumps older than KEEP_DAYS (by file time); other files in the folder are never touched. Returns how many went. */
    public static function prune(string $dir, int $now): int
    {
        $gone = 0;
        foreach (glob($dir . '/' . self::PREFIX . '*.sql.gz') ?: [] as $f) {
            $m = @filemtime($f);
            if ($m !== false && $m < $now - self::KEEP_DAYS * 86400 && @unlink($f)) {
                $gone++;
            }
        }
        return $gone;
    }
}
