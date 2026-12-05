<?php
declare(strict_types=1);

// GOLIVE1 (no database): one retry on MySQL 1615 "Prepared statement needs to be re-prepared", never on anything else;
// the payment-start and coupon limits (values and the "Try again in ..." message with the real wait). Run: php tests/golive_db_retry_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\MemoryRateLimitStore;
use Pratyangi\Http\RateLimiter;
use Pratyangi\ReconnectingPdo;

$t = new TestCase('golive_db_retry_test');
$err = static function (int $code, string $msg): \PDOException {
    $e = new \PDOException($msg);
    $e->errorInfo = ['HY000', $code, $msg];
    return $e;
};

$t->test('1615: run once more, then it works; a second 1615 goes up; other errors are never retried', function () use ($t, $err): void {
    $calls = 0;
    $r = ReconnectingPdo::onceMore(function () use (&$calls, $err) { if (++$calls === 1) { throw $err(1615, 'SQLSTATE[HY000]: General error: 1615 Prepared statement needs to be re-prepared'); } return 'ran'; });
    $t->same(['ran', 2], [$r, $calls], 'retried once');
    $calls = 0;
    $e = $t->throws(\PDOException::class, function () use (&$calls, $err): void { ReconnectingPdo::onceMore(function () use (&$calls, $err) { $calls++; throw $err(1615, 'needs to be re-prepared'); }); });
    $t->same([1615, 2], [$e->errorInfo[1], $calls], 'two 1615 = the error goes up, no third try');
    $calls = 0;
    $t->throws(\PDOException::class, function () use (&$calls, $err): void { ReconnectingPdo::onceMore(function () use (&$calls, $err) { $calls++; throw $err(1062, "Duplicate entry '1615' for key 'uq_shop_orders_customer_key'"); }); });
    $t->same(1, $calls, 'a duplicate key (even with 1615 in the data) is not retried');
    $second = $err(1615, 'needs to be re-prepared (second)');
    $n = 0;
    $got = $t->throws(\PDOException::class, function () use (&$n, $err, $second): void { ReconnectingPdo::onceMore(function () use (&$n, $err, $second) { if (++$n === 1) { throw $err(1615, 'first'); } throw $second; }); });
    $t->ok($got === $second, 'the retry\'s own error is rethrown unchanged (same object, code, message)');
    $deadlock = $err(1213, 'Deadlock found');
    $got = $t->throws(\PDOException::class, function () use ($deadlock): void { ReconnectingPdo::onceMore(function () use ($deadlock) { throw $deadlock; }); });
    $t->ok($got === $deadlock, 'a non-1615 error is rethrown unchanged, never retried (a deadlock rolled the transaction back: repeating would run half of it)');
    $t->ok(!ReconnectingPdo::isReprepare($err(1213, 'Deadlock found')) && ReconnectingPdo::isReprepare($err(0, 'General error: Prepared statement needs to be re-prepared')), 'detection by code or exact wording');
});

$t->test('the statement class retries at execute() (emulated prepares send SQL there)', function () use ($t): void {
    $src = (string) file_get_contents(dirname(__DIR__) . '/app/RetryingStatement.php');
    $db = (string) file_get_contents(dirname(__DIR__) . '/app/Db.php');
    $t->ok(str_contains($src, 'ReconnectingPdo::onceMore(fn (): bool => parent::execute($params))'), 'execute() goes through onceMore');
    $t->ok(str_contains($db, '\PDO::ATTR_EMULATE_PREPARES => true,') && str_contains($db, '\PDO::ATTR_STATEMENT_CLASS => [RetryingStatement::class]'), 'Db::connectWith: emulated + RetryingStatement');
});

$t->test('limits: payment start 8 per 10 min, coupon 15 per 10 min; the refusal says the real wait', function () use ($t): void {
    $ctx = static fn (): Context => new Context(Helpers::request('POST', '/x'), 'rid', 0, static fn (): ?array => null);
    $limiter = new RateLimiter(new MemoryRateLimitStore(), new \FixedClock(1798000400.0)); // 200 s into a 600 s window (1798000200 is a window start)
    foreach (['payment_order' => 8, 'coupon' => 15] as $bucket => $limit) {
        for ($i = 1; $i <= $limit; $i++) {
            $c = $ctx();
            $limiter->consumeSubject($bucket, 'customer:7', $c);
        }
        $t->same($limit . ';w=600', $c->headers['RateLimit-Policy'], $bucket . ' policy');
        $e = $t->throws(ApiException::class, fn () => $limiter->consumeSubject($bucket, 'customer:7', $ctx()));
        $t->same([429, 'Too many attempts. Please try again in 7 minutes.'], [$e->status, $e->getMessage()], $bucket . ': 400 s left = 7 minutes');
        $limiter->consumeSubject($bucket, 'customer:8', $ctx()); // another customer is counted apart
        $limiter->giveBack($bucket, 'customer:7');
        $limiter->giveBack($bucket, 'customer:7');
        $limiter->consumeSubject($bucket, 'customer:7', $ctx()); // given back = allowed again
    }
    $t->same('Too many attempts. Please try again in 45 seconds.', 'Too many attempts. Please try again in ' . RateLimiter::wait(45) . '.', 'short waits in seconds');
});
exit($t->finish());
