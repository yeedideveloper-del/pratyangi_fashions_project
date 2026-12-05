<?php
declare(strict_types=1);

namespace Pratyangi;

/**
 * VERIFY35: a PDO that reconnects ONCE when MySQL dropped the connection (2006 gone away, 2013 lost during query), only outside a
 * transaction (inside one the work is lost: the error goes up). GOLIVE1: prepares are emulated, so prepare() pings first (see there).
 */
final class ReconnectingPdo extends \PDO
{
    /** @param array<int,mixed> $options */
    public function __construct(private string $dsnValue, private string $userValue, #[\SensitiveParameter] private string $passValue, private array $optionsValue)
    {
        parent::__construct($dsnValue, $userValue, $passValue, $optionsValue);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (!$this->inTransaction()) {
            // GOLIVE1: emulated prepares do not reach MySQL, so a dropped connection would only show at execute(), past this retry.
            // shortcut: one tiny round trip per prepare outside a transaction; track idle time and ping only after a pause if it ever shows in timings
            $this->retry(fn () => parent::exec('DO 1'));
        }
        return $this->retry(fn () => parent::prepare($query, $options));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        return $this->retry(fn () => $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs));
    }

    public function exec(string $statement): int|false
    {
        return $this->retry(fn () => parent::exec($statement));
    }

    /** GOLIVE1: 1615 "Prepared statement needs to be re-prepared": the statement did not run, one retry is safe (also in a transaction). */
    public static function isReprepare(\PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1615 || str_contains($e->getMessage(), 'needs to be re-prepared');
    }

    /** GOLIVE1: runs $run; on 1615 runs it exactly once more (anything else, or a second 1615, goes up). */
    public static function onceMore(\Closure $run): mixed
    {
        try {
            return $run();
        } catch (\PDOException $e) {
            if (!self::isReprepare($e)) {
                throw $e;
            }
            return $run();
        }
    }

    public static function isDrop(\PDOException $e): bool
    {
        return in_array((int) ($e->errorInfo[1] ?? 0), [2006, 2013], true) || preg_match('/\b(2006|2013)\b|server has gone away|Lost connection/', $e->getMessage()) === 1;
    }

    private function retry(\Closure $run): mixed
    {
        try {
            return self::onceMore($run); // GOLIVE1: 1615 = same connection, run once more
        } catch (\PDOException $e) {
            if (!self::isDrop($e) || $this->inTransaction()) {
                throw $e;
            }
            parent::__construct($this->dsnValue, $this->userValue, $this->passValue, $this->optionsValue); // shortcut: re-runs the PDO constructor (works on PHP 8.2/8.3); if a PHP version forbids it, swap to a connection holder
            return $run();
        }
    }
}
