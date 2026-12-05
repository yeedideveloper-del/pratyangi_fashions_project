<?php
declare(strict_types=1);

// FIX2: backup round trip. Dumps the _test database with Backup::dump, restores the dump into pratyangi_restore_test (same throwaway
// server), compares tables, row counts and a tricky row. PF_KEEP_RESTORE=1 keeps the restored database so the db tests can run on it
// (tools\run_db.ps1 -Db pratyangi_restore_test); otherwise it is dropped.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Db;
use Pratyangi\Support\Backup;

const RESTORE_DB = 'pratyangi_restore_test';
$t = new TestCase('db_backup_test');
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$tricky = "O'Brien \\ \"quoted\" ; -- not a comment\nनमस्ते 😀";
$pdo->prepare('INSERT INTO shop_customers (name, email, password_hash, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3), NOW(3))')
    ->execute([$tricky, 'backup@example.com', null]);
$id = (int) $pdo->lastInsertId();

$t->test('dump, restore into a second _test database, same tables, counts and values', function () use ($t, $pdo, $tricky, $id): void {
    $dir = Tmp::dir('pf_backup_');
    $file = Backup::dump($pdo, $dir, time());
    $t->ok(is_file($file) && str_ends_with($file, '.sql.gz'), 'a .sql.gz file');
    $t->same([], glob($dir . '/*.part'), 'no half file left');
    $sql = (string) gzdecode((string) file_get_contents($file));
    $t->contains('-- end of backup', $sql);

    $pdo->exec('DROP DATABASE IF EXISTS `' . RESTORE_DB . '`');
    $pdo->exec('CREATE DATABASE `' . RESTORE_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $r = Db::connectWith(getenv('PF_TEST_DB_HOST') ?: '127.0.0.1', (int) getenv('PF_TEST_DB_PORT'), RESTORE_DB, (string) getenv('PF_TEST_DB_USER'), (string) getenv('PF_TEST_DB_PASS'));
    $r->exec($sql);

    $tables = static fn (\PDO $p): array => $p->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
    $t->same($tables($pdo), $tables($r), 'same tables');
    foreach ($tables($pdo) as $table) {
        $count = static fn (\PDO $p): int => (int) $p->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
        $t->same($count($pdo), $count($r), "$table rows");
    }
    $row = static fn (\PDO $p): array => $p->query('SELECT id, name, email, password_hash, email_verified_at FROM shop_customers WHERE id = ' . $id)->fetch();
    $t->same($row($pdo), $row($r), 'the tricky row comes back byte for byte (quotes, backslash, newline, Hindi, emoji, NULL, DATETIME(3))');
    $t->same($tricky, $row($r)['name']);
    // MySQL echoes "CHARACTER SET utf8mb4" for a column whose collation was given explicitly: the same definition
    $create = static fn (\PDO $p): string => (string) preg_replace(['/AUTO_INCREMENT=\d+ /', '/ CHARACTER SET utf8mb4/'], '', (string) $p->query('SHOW CREATE TABLE shop_orders')->fetch(\PDO::FETCH_NUM)[1]);
    $t->ok($create($pdo) === $create($r), 'keys and foreign keys restored (shop_orders definition equal)');
    if (getenv('PF_KEEP_RESTORE') !== '1') {
        $pdo->exec('DROP DATABASE `' . RESTORE_DB . '`');
    }
});

$t->test('prune: only this tool\'s dumps older than 14 days go', function () use ($t): void {
    $dir = Tmp::dir('pf_prune_');
    $now = time();
    foreach (['shop-old.sql.gz' => 15, 'shop-new.sql.gz' => 13, 'other-old.sql.gz' => 30, 'shop-old.txt' => 30] as $name => $days) {
        file_put_contents("$dir/$name", 'x');
        touch("$dir/$name", $now - $days * 86400);
    }
    $t->same(1, Backup::prune($dir, $now));
    $left = array_map('basename', glob("$dir/*"));
    sort($left);
    $t->same(['other-old.sql.gz', 'shop-new.sql.gz', 'shop-old.txt'], $left);
});

DbGuard::clean($pdo);
exit($t->finish());
