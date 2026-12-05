<?php
declare(strict_types=1);

namespace Pratyangi\Support;

/** FIX2: the server-check "php patched" row: the lowest PHP release per branch with the current security fixes. */
final class PhpPatch
{
    public const MIN = ['8.3' => '8.3.36', '8.4' => '8.4.27', '8.5' => '8.5.12'];

    public static function ok(string $version): bool
    {
        $branch = implode('.', array_slice(explode('.', $version), 0, 2));
        if (isset(self::MIN[$branch])) {
            return version_compare($version, self::MIN[$branch], '>=');
        }
        return version_compare($version, '8.6.0', '>='); // older than 8.3: unsupported; newer than 8.5: after these fixes
    }
}
