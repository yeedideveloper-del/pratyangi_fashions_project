<?php
declare(strict_types=1);

// FIX-61: every asset and view is valid UTF-8 with no U+FFFD (a stray 0xB0 once turned the CSS star "\2605" into "°5" = "�5" on the page).
// No database. Run: php tests/encoding_test.php
require __DIR__ . '/lib/TestCase.php';

$t = new TestCase('encoding_test');
$root = dirname(__DIR__);
$files = array_merge(glob("$root/public/assets/*.css") ?: [], glob("$root/public/assets/css/*.css") ?: [], glob("$root/public/assets/*.js") ?: []);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/app/Views", FilesystemIterator::SKIP_DOTS)) as $f) {
    if (str_ends_with((string) $f, '.php')) {
        $files[] = (string) $f;
    }
}
$t->test('assets and views: valid UTF-8, no U+FFFD (' . count($files) . ' files)', function () use ($t, $files, $root): void {
    $t->ok(count($files) > 50, 'the files were found');
    foreach ($files as $f) {
        foreach (file($f) ?: [] as $i => $line) {
            $name = substr($f, strlen($root) + 1) . ':' . ($i + 1);
            $t->ok(mb_check_encoding($line, 'UTF-8'), $name . ' is not valid UTF-8 (a stray byte such as 0xB0)');
            $t->ok(!str_contains($line, "\u{FFFD}"), $name . ' holds U+FFFD');
        }
    }
});
exit($t->finish());
