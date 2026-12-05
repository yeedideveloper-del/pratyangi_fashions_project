<?php
declare(strict_types=1);

// FIX2: tools/check_errors.php logic (new lines only, rotation, masking) and both CLI tools refusing the web.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Support\ErrorCheck;

$t = new TestCase('ops_tools_test');

$t->test('error check: counts only new lines, last 5, starts over after rotation', function () use ($t): void {
    $dir = Tmp::dir('pf_errchk_');
    $log = "$dir/error.log";
    $pos = "$dir/.pos";
    $t->same(['count' => 0, 'last' => []], ErrorCheck::scan($log, $pos), 'no log yet');
    file_put_contents($log, implode("\n", array_map(static fn (int $i): string => "line $i", range(1, 7))) . "\n");
    $r = ErrorCheck::scan($log, $pos);
    $t->same(7, $r['count']);
    $t->same(['line 3', 'line 4', 'line 5', 'line 6', 'line 7'], $r['last']);
    $t->same(0, ErrorCheck::scan($log, $pos)['count'], 'nothing new on the next day');
    file_put_contents($log, "line 8\n", FILE_APPEND);
    $t->same(['count' => 1, 'last' => ['line 8']], ErrorCheck::scan($log, $pos));
    file_put_contents($log, "after rotation\n");
    $t->same(['count' => 1, 'last' => ['after rotation']], ErrorCheck::scan($log, $pos), 'a smaller file was rotated: read from the start');
});

$t->test('error check: e-mails, phone numbers and tokens are masked', function () use ($t): void {
    $line = ErrorCheck::mask('x | error | auth | r1 | failed | {"to":"a.b@example.com","phone":"+919876543210","t":"' . str_repeat('a1', 20) . '","order":"PF12345"}');
    $t->ok(!str_contains($line, 'example.com') && !str_contains($line, '9876543210') && !str_contains($line, str_repeat('a1', 20)), $line);
    $t->contains('[email]', $line);
    $t->contains('[phone]', $line);
    $t->contains('[token]', $line);
    $t->contains('PF12345', $line, 'order numbers stay readable');
});

$t->test('both tools refuse to run from the web (no CLI = 404, nothing done)', function () use ($t): void {
    foreach (['backup_db.php', 'check_errors.php'] as $tool) {
        $src = (string) file_get_contents(dirname(__DIR__) . '/tools/' . $tool);
        $t->ok(strpos($src, "if (PHP_SAPI !== 'cli') {\n    http_response_code(404);\n    exit;\n}") < strpos($src, 'require'), "$tool checks CLI before loading anything");
    }
    $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/backup_db.php', dirname(__DIR__) . '/public/x'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $t->same(2, proc_close($p), 'exit 2');
    $t->contains('refusing: the backup folder is inside the web root', $out);
    $t->ok(!is_dir(dirname(__DIR__) . '/public/x'), 'no folder made');
});

exit($t->finish());
