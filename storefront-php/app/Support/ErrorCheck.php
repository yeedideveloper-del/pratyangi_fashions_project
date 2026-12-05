<?php
declare(strict_types=1);

namespace Pratyangi\Support;

/**
 * FIX2: what is new in error.log since the last check. The read position is kept in a small state file next to the log.
 * A log that got smaller was rotated: it is read from the start. Lines are masked again before they leave the server.
 */
final class ErrorCheck
{
    /** @return array{count:int,last:list<string>} */
    public static function scan(string $log, string $stateFile): array
    {
        $from = is_file($stateFile) ? (int) @file_get_contents($stateFile) : 0;
        clearstatcache(true, $log);
        $size = is_file($log) ? (int) filesize($log) : 0;
        if ($size < $from) {
            $from = 0;
        }
        $lines = [];
        if ($size > $from) {
            $h = fopen($log, 'rb');
            fseek($h, $from);
            $chunk = (string) stream_get_contents($h);
            fclose($h);
            $lines = array_values(array_filter(explode("\n", $chunk), static fn (string $l): bool => trim($l) !== ''));
        }
        @file_put_contents($stateFile, (string) $size, LOCK_EX);
        return ['count' => count($lines), 'last' => array_map(self::mask(...), array_slice($lines, -5))];
    }

    /** E-mail addresses, phone numbers and long tokens are masked; a line is cut at 400 characters. */
    public static function mask(string $line): string
    {
        $line = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $line);
        $line = (string) preg_replace('/(?<!\d)(?:\+?91[ -]?)?[6-9]\d{9}(?!\d)/', '[phone]', $line);
        $line = (string) preg_replace('/\b[A-Za-z0-9_\-]{32,}\b/', '[token]', $line);
        return mb_strimwidth($line, 0, 400, '…');
    }
}
