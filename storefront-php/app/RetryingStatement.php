<?php
declare(strict_types=1);

namespace Pratyangi;

/**
 * GOLIVE1: MySQL error 1615 "Prepared statement needs to be re-prepared" (the server dropped its cached copy of a table, e.g. a small
 * table_definition_cache on shared hosting) means the statement did NOT run, so running it once more is safe, also inside a transaction.
 * Used through PDO::ATTR_STATEMENT_CLASS (Db::connectWith); with emulated prepares execute() is where the SQL reaches the server.
 */
class RetryingStatement extends \PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        return ReconnectingPdo::onceMore(fn (): bool => parent::execute($params));
    }
}
