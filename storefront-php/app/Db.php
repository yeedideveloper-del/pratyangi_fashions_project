<?php
declare(strict_types=1);

namespace Pratyangi;

/** The one place a database connection is made. */
final class Db
{
    public static function connect(Config $config): \PDO
    {
        return self::connectWith($config->dbHost, $config->dbPort, $config->dbName, $config->dbUser, $config->dbPassword());
    }

    public static function connectWith(string $host, int $port, string $name, string $user, string $password): \PDO
    {
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4';
        return new ReconnectingPdo($dsn, $user, $password, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            // GOLIVE1: emulated prepares = no server-side prepared statements, so no error 1615 "needs to be re-prepared" (staging 18 Nov).
            // Safe here: no LIMIT/OFFSET placeholders and no raw booleans in any execute(); PHP 8.1+ still returns ints as ints.
            \PDO::ATTR_EMULATE_PREPARES => true,
            \PDO::ATTR_STATEMENT_CLASS => [RetryingStatement::class], // one retry on 1615 at execute()
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
            \PDO::ATTR_TIMEOUT => 5,
            // every DATETIME is UTC; UTC_TIMESTAMP(3) and NOW(3) agree
            \PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'",
        ]);
    }
}
