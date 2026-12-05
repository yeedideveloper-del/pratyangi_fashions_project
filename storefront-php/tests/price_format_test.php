<?php
declare(strict_types=1);

// No database. UI9c: one price format, PHP (View::rs / View::paise) and JS (site.js PratyangiMoney) give the same text; no "Rs." left in views or scripts.
require __DIR__ . '/lib/TestCase.php';
require dirname(__DIR__) . '/app/bootstrap.php';

use Pratyangi\Views\View;

$t = new TestCase('price_format_test');
$cases = [[0, '₹0'], [999, '₹999'], [1000, '₹1,000'], [100000, '₹1,00,000'], [1888.95, '₹1,888.95'], [1799, '₹1,799'], [0.5, '₹0.50']];

$t->test('PHP View::rs', function () use ($t, $cases): void {
    foreach ($cases as [$in, $out]) {
        $t->same($out, View::rs($in), (string) $in);
    }
    $t->same('₹1,888.95', View::paise(188895));
});

$t->test('JS PratyangiMoney matches PHP', function () use ($t, $cases): void {
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.js');
    $t->ok(preg_match('/function money\(rupees\) \{.*?\n  \}/s', $js, $m) === 1, 'money() in site.js');
    $script = $m[0] . ';console.log(JSON.stringify(' . json_encode(array_column($cases, 0)) . '.map(money)))';
    $raw = @shell_exec('node -e ' . escapeshellarg($script));
    if (!is_string($raw) || $raw === '') {
        echo "  SKIP   node not available\n";
        return;
    }
    $got = json_decode($raw, true);
    $t->same(array_column($cases, 1), $got);
});

$t->test('FIX3: price shown as is; JS GST inside + CGST/SGST/IGST split match PHP Gst (2,599 -> 123.76, 61.88 + 61.88)', function () use ($t): void {
    $items = [[11499, 5], [1199.5, 5], [599, 12], [60.5, 5], [999.99, 18], [100, 0], [100, null]];
    $php = array_map(static fn (array $i): ?float => View::incl(['price' => $i[0], 'taxPercent' => $i[1]]), $items);
    $t->same([11499.0, 1199.5, 599.0, 60.5, 999.99, 100.0, null], $php);
    $site = (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.js');
    $bag = (string) file_get_contents(dirname(__DIR__) . '/public/assets/bag-page.js');
    $t->ok(preg_match('/function incl\(p\) \{[^\n]*\n/', $site, $m) === 1, 'incl() in site.js');
    $t->ok(preg_match('/function gstInside[^\n]*\n/', $bag, $g) === 1 && preg_match('/function lineInclPaise[^\n]*\n/', $bag, $b) === 1 && preg_match('/function gstSplit\(.*?\n  \}\n/s', $bag, $s) === 1, 'bag-page helpers');
    $taxCases = [[259900, 500], [1149900, 500], [119950, 500], [59900, 1200], [299997, 500], [1, 500], [100, 0]];
    $script = $m[0] . $g[0] . $b[0] . $s[0] . 'var L=' . json_encode($items) . ',T=' . json_encode($taxCases) . ';console.log(JSON.stringify([L.map(function(i){return incl({price:i[0],taxPercent:i[1]});}),'
        . 'L.slice(0,6).map(function(i){return lineInclPaise({priceInr:i[0],taxPercent:i[1]},3);}),T.map(function(c){return gstInside(c[0],c[1]);}),gstSplit([12376,1,1],"Telangana"),gstSplit([12376],"Karnataka")]))';
    $raw = @shell_exec('node -e ' . escapeshellarg($script));
    if (!is_string($raw) || $raw === '') {
        echo "  SKIP   node not available\n";
        return;
    }
    [$js, $lines, $jsTax, $intra, $inter] = json_decode($raw, true);
    $t->same(array_map(static fn (?float $v) => $v === null ? null : $v, $php), array_map(static fn ($v) => $v === null ? null : (float) $v, $js));
    $t->same(array_map(static fn (array $i): int => (int) round($i[0] * 100) * 3, array_slice($items, 0, 6)), $lines, 'a line of 3 = price x 3, nothing added');
    $t->same(array_map(static fn (array $c): int => \Pratyangi\Support\Gst::inside($c[0], $c[1]), $taxCases), $jsTax, 'JS GST inside = PHP');
    $t->same(12376, $jsTax[0], '2,599.00 at 5% has 123.76 GST inside');
    $t->same(\Pratyangi\Support\Gst::split([12376, 1, 1], 'Telangana'), $intra);
    $t->same(['cgst' => 0, 'sgst' => 0, 'igst' => 12376], $inter);
});

$t->test('no "Rs." in views or scripts', function () use ($t): void {
    $root = dirname(__DIR__);
    $hits = [];
    foreach ([...glob($root . '/app/Views/{,*/}*.php', GLOB_BRACE), ...glob($root . '/public/assets/*.js'), ...glob($root . '/app/Mail/*.php')] as $f) {
        if (preg_match('/Rs\.\s?\d|\'Rs\. \'/', (string) file_get_contents($f)) === 1) {
            $hits[] = basename($f);
        }
    }
    $t->same([], $hits);
});
exit($t->finish());
