<?php
declare(strict_types=1);

// AutoSSL / ACME: /.well-known/ must never be redirected (www -> bare, http -> https) or denied as a dotfile.
// Fails if the exemption is missing from the repo's public/.htaccess, is not the first rewrite rule, or tools/build_deploy.ps1 (which builds staging + live from the previous zip's .htaccess) would not add it.
// Run: php tests/htaccess_wellknown_test.php   (no server, no database; the merge check needs powershell and is skipped without it)
require __DIR__ . '/lib/TestCase.php';

$t = new TestCase('htaccess_wellknown_test');
$root = dirname(__DIR__);
const WK = 'RewriteRule ^\.well-known/ - [L]';
/** the first rewrite rule/cond after RewriteEngine On (comments and blanks skipped) */
$firstRule = static function (string $ht): string {
    $lines = preg_split('/\r?\n/', $ht);
    $i = array_search('RewriteEngine On', array_map('trim', $lines), true);
    foreach (array_slice($lines, (int) $i + 1) as $l) {
        $l = trim($l);
        if ($l !== '' && $l[0] !== '#') {
            return $l;
        }
    }
    return '';
};

$t->test('repo .htaccess: the /.well-known/ exemption is the first rule, before the www, https and dotfile rules', function () use ($t, $root, $firstRule): void {
    $ht = (string) file_get_contents($root . '/public/.htaccess');
    $t->same(WK, $firstRule($ht), 'first rule after RewriteEngine On');
    $t->ok(strpos($ht, WK) < strpos($ht, 'RewriteCond %{HTTP_HOST} ^www'), 'before the www redirect');
    $t->ok(strpos($ht, WK) < strpos($ht, '(^|/)\. - [F,L]'), 'before the dotfile deny');
});

$t->test('build_deploy Merge-Htaccess adds the exemption to a previous zip .htaccess that lacks it', function () use ($t, $root, $firstRule): void {
    $ps = shell_exec('where powershell 2>NUL');
    if (!$ps) {
        echo "  skip (no powershell)\n";
        return;
    }
    $src = (string) file_get_contents($root . '/tools/build_deploy.ps1');
    $t->ok(preg_match('/function Merge-Htaccess.*?\r?\n\}/s', $src, $m) === 1, 'function found');
    $prev = "Options -Indexes\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteRule (^|/)\\. - [F,L]\n</IfModule>\n";
    $script = $m[0] . "\n\$prev = [Console]::In.ReadToEnd()\n[Console]::Out.Write((Merge-Htaccess \$prev ''))\n";
    $p = proc_open(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $prev);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    $t->same(WK, $firstRule($out), 'merged file: first rule after RewriteEngine On');
    $t->same(1, substr_count($out, WK), 'added once');
    $p = proc_open(['powershell', '-NoProfile', '-NonInteractive', '-Command', $m[0] . "\n\$prev = [Console]::In.ReadToEnd()\n[Console]::Out.Write((Merge-Htaccess \$prev ''))\n"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $out);
    fclose($pipes[0]);
    $again = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    $t->same(1, substr_count($again, WK), 'a file that already has it is not changed again');
});

exit($t->finish());
