<?php
declare(strict_types=1);

// VERIFY35: a dropped MySQL connection (KILLed from a second connection) is reopened once outside a transaction; inside one it throws.
// Also the cron path: tools/recover_payments.php = App::create($config)->paymentService()->recover().

require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

$t = new TestCase('db_reconnect_test');
$pdo = DbGuard::connect();
$killer = DbGuard::connect();
$kill = static function (int $id) use ($killer): void {
    $killer->exec('KILL ' . $id);
    usleep(200000);
};
$id = static fn (\PDO $p): int => (int) $p->query('SELECT CONNECTION_ID()')->fetchColumn();

$t->test('outside a transaction: the dropped connection is reopened and the statement runs', function () use ($t, $pdo, $kill, $id): void {
    $t->ok($pdo instanceof \Pratyangi\ReconnectingPdo, 'Db::connectWith gives the reconnecting PDO');
    $before = $id($pdo);
    $kill($before);
    $stmt = $pdo->prepare('SELECT ? + 1');
    $stmt->execute([41]);
    $t->same(42, (int) $stmt->fetchColumn(), 'prepare after the drop works');
    $t->ok($id($pdo) !== $before, 'a new connection id');
    $kill($id($pdo));
    $t->same(1, (int) $pdo->query('SELECT 1')->fetchColumn(), 'query() reconnects too');
    $t->same(0, $pdo->exec('DO 1'), 'exec() works after reconnects');
    $t->same('+00:00', (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn(), 'the init command ran on the new connection');
});

$t->test('inside a transaction: no reconnect, the error goes up', function () use ($t, $pdo, $kill, $id): void {
    $pdo->beginTransaction();
    $kill($id($pdo));
    $e = $t->throws(\PDOException::class, static fn () => $pdo->query('SELECT 1'));
    $t->ok(\Pratyangi\ReconnectingPdo::isDrop($e), 'it was the drop (2006/2013)');
});

$t->test('cron recover_payments path survives a drop between two runs', function () use ($t, $killer): void {
    $env = static fn (string $k): string => (string) getenv($k);
    $config = Helpers::config(['DB_HOST' => $env('PF_TEST_DB_HOST') ?: '127.0.0.1', 'DB_PORT' => $env('PF_TEST_DB_PORT'), 'DB_NAME' => $env('PF_TEST_DB_NAME'), 'DB_USER' => $env('PF_TEST_DB_USER'), 'DB_PASS' => $env('PF_TEST_DB_PASS'),
        'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_reconnect', 'RAZORPAY_KEY_SECRET' => 'unused-test-secret']);
    DbGuard::clean($killer); // no stale order => recover() never calls Razorpay
    $service = Pratyangi\App::create($config)->paymentService();
    $service->recover(); // opens the App's connection
    $mine = (int) $killer->query('SELECT CONNECTION_ID()')->fetchColumn();
    $ids = $killer->prepare('SELECT id FROM information_schema.processlist WHERE id <> ? AND db = DATABASE()');
    $ids->execute([$mine]);
    $n = 0;
    foreach ($ids->fetchAll(\PDO::FETCH_COLUMN) as $other) {
        $killer->exec('KILL ' . (int) $other);
        $n++;
    }
    usleep(200000);
    $t->ok($n >= 1, 'the cron connection was killed');
    $t->ok(is_array($service->recover()), 'recover() runs again after the drop');
});

$t->test('GOLIVE1: emulated prepares + the retrying statement class; ints stay ints; a duplicate key is still a 1062; the drop check works', function () use ($t, $kill, $id): void {
    $pdo = DbGuard::connect(); // its own connection: the test above leaves one killed inside a transaction
    $t->ok($pdo->getAttribute(\PDO::ATTR_EMULATE_PREPARES) != false, 'emulated prepares on (the driver reports it as 1)');
    $st = $pdo->prepare('SELECT CAST(? AS SIGNED) + 1 AS n, CAST(? AS SIGNED) AS m, ? AS s'); // emulated: a bare placeholder is sent as a quoted string (? + 1 would be a DOUBLE); app SQL has no arithmetic on placeholders
    $t->ok($st instanceof \Pratyangi\RetryingStatement, 'statements are RetryingStatement');
    $st->execute([41, '7', 'x']);
    $row = $st->fetch();
    $t->same([42, 7, 'x'], [$row['n'], $row['m'], $row['s']], 'ints stay ints with emulation (PHP 8.1+ mysqlnd)');
    $pdo->exec('CREATE TEMPORARY TABLE golive_t (id INT PRIMARY KEY, n INT)');
    $ins = $pdo->prepare('INSERT INTO golive_t (id, n) VALUES (?, ?)');
    $ins->execute([1, 5]);
    $e = $t->throws(\PDOException::class, fn () => $ins->execute([1, 6]));
    $t->same(1062, (int) $e->errorInfo[1], 'duplicate key still raised (not retried)');
    $t->same(5, $pdo->query('SELECT n FROM golive_t WHERE id = 1')->fetchColumn(), 'no second row, value kept');
    $pdo->beginTransaction();
    $up = $pdo->prepare('UPDATE golive_t SET n = ? WHERE id = ?');
    $up->execute([9, 1]);
    $t->same(1, $up->rowCount(), 'rowCount through RetryingStatement');
    $pdo->exec('CREATE TEMPORARY TABLE golive_ai (id INT AUTO_INCREMENT PRIMARY KEY, v INT)');
    $ai = $pdo->prepare('INSERT INTO golive_ai (v) VALUES (?)');
    $ai->execute([1]);
    $ai->execute([2]);
    $t->same('2', $pdo->lastInsertId(), 'lastInsertId through RetryingStatement, inside a transaction');
    $pdo->rollBack();
    $t->same(5, $pdo->query('SELECT n FROM golive_t WHERE id = 1')->fetchColumn(), 'transactions unchanged');
    $before = $id($pdo);
    $kill($before);
    $st = $pdo->prepare('SELECT ? * 2');
    $st->execute([21]);
    $t->same(42, (int) $st->fetchColumn(), 'a drop before prepare is still reopened (the ping)');
});
exit($t->finish());
