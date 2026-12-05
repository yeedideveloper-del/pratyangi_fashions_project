<?php
declare(strict_types=1);
// EP3 zero-broken check. CLI only (tools/ is outside the web root, and this refuses any web call).
// Crawls the storefront: home, hamburger menu, every category/listing page linked there, up to 50 product pages, every tile.
// Every internal link found on those pages must answer 200 (a logged-out /account* or /checkout* -> /login redirect counts as OK);
// every <img> (src + first srcset entry) must answer 200 with an image/* type. Then lists the ERP admin pages from the ERP's
// nav (app/layout.php) and checks each: logged out = redirect to login (never 5xx/PHP error); with ERP_CHECK_COOKIE = 200 + images OK.
// Usage: php tools/check_site.php [shop base url] [--erp=<scratch ERP url>] [--erp-dir=<ERP project folder>]
// Local only: refuses any host that is not 127.0.0.1/localhost. Exit 0 = nothing broken.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = array_slice($argv, 1);
$opt = static function (string $k) use ($args): ?string { foreach ($args as $a) { if (str_starts_with($a, "--$k=")) { return substr($a, strlen($k) + 3); } } return null; };
$shop = rtrim(array_values(array_filter($args, static fn ($a) => !str_starts_with($a, '--')))[0] ?? 'http://127.0.0.1:8100', '/');
$erp = $opt('erp');
$erpDir = $opt('erp-dir') ?? 'E:/Testing fashion store/superadmin.pratyangi.com/public';
foreach (array_filter([$shop, $erp]) as $u) {
    if (!in_array(parse_url($u, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) { fwrite(STDERR, "refusing: $u is not local\n"); exit(2); }
}

$cache = [];
/** @return array{0:int,1:string,2:string,3:string} status, content-type, location, body */
$get = static function (string $url, string $cookie = '') use (&$cache): array {
    $k = $cookie . ' ' . $url;
    if (isset($cache[$k])) { return $cache[$k]; }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'header' => $cookie !== '' ? "Cookie: $cookie\r\n" : '']]);
    $body = @file_get_contents($url, false, $ctx);
    $h = $http_response_header ?? [];
    $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $h[0] ?? '', $m) ? (int) $m[1] : 0;
    $type = ''; $loc = '';
    foreach ($h as $line) {
        if (stripos($line, 'content-type:') === 0) { $type = strtolower(trim(substr($line, 13))); }
        if (stripos($line, 'location:') === 0) { $loc = trim(substr($line, 9)); }
    }
    return $cache[$k] = [$status, $type, $loc, $body === false ? '' : $body];
};
$abs = static fn (string $base, string $href): string => preg_match('#^https?://#i', $href) ? $href : $base . '/' . ltrim($href, '/');
/** internal hrefs and image urls on a page */
$parse = static function (string $html): array {
    $links = []; $imgs = [];
    preg_match_all('/<a\b[^>]*\bhref="([^"]*)"/i', $html, $m);
    foreach ($m[1] as $h) {
        $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5);
        if ($h === '' || str_starts_with($h, '#') || str_starts_with($h, '//') || preg_match('#^(mailto|tel|https?|javascript|whatsapp):#i', $h)) { continue; }
        $links[strtok($h, '#')] = true;
    }
    preg_match_all('/<img\b[^>]*>/i', $html, $m);
    foreach ($m[0] as $tag) {
        if (preg_match('/\bsrc="([^"]+)"/i', $tag, $s) && !str_starts_with($s[1], 'data:')) { $imgs[html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5)] = true; }
        if (preg_match('/\bsrcset="([^"]+)"/i', $tag, $s)) { $imgs[html_entity_decode(strtok(trim($s[1]), ' '), ENT_QUOTES | ENT_HTML5)] = true; }
    }
    return [array_keys($links), array_keys($imgs)];
};
$fails = []; $okLinks = 0; $okImgs = 0;
$phpError = static fn (string $b): bool => preg_match('/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>|^(PHP )?(Fatal error|Warning|Notice):/m', $b) === 1;
$checkImgs = static function (string $base, string $page, array $imgs, string $cookie = '') use ($get, $abs, &$fails, &$okImgs): void {
    foreach ($imgs as $src) {
        if (preg_match('#^https?://#i', $src) && !in_array(parse_url($src, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) { continue; } // external images are not ours to check offline
        $u = $abs($base, $src);
        for ($hop = 0; $hop < 3; $hop++) { // /img redirects a missing photo to the placeholder: follow it, the end must be an image
            [$st, $type, $loc] = $get($u, $cookie);
            if (!in_array($st, [301, 302, 303, 307, 308], true) || $loc === '') { break; }
            $u = $abs($base, $loc);
        }
        if ($st === 200 && (str_starts_with($type, 'image/'))) { $okImgs++; } else { $fails[] = "IMG  $st $type  $src  (on $page)"; }
    }
};

// ---- storefront
[$st, , , $home] = $get($shop . '/');
if ($st !== 200) { echo "FAIL home answered $st\n"; exit(1); }
$pages = ['/' => $home]; $allLinks = [];
[$links, $imgs] = $parse($home);
$checkImgs($shop, '/', $imgs);
$crawl = array_values(array_filter($links, static fn ($l) => preg_match('#^/(collection/|new-arrivals|product\?)#', $l) === 1));
$products = 0;
while (($u = array_shift($crawl)) !== null) {
    if (isset($pages[$u])) { continue; }
    if (str_starts_with($u, '/product?')) { if ($products >= 50) { continue; } $products++; }
    [$st, , , $b] = $get($abs($shop, $u));
    $pages[$u] = $b;
    if ($st !== 200 || $phpError($b)) { $fails[] = "PAGE $st  $u" . ($phpError($b) ? '  (PHP error text)' : ''); continue; }
    [$l2, $i2] = $parse($b);
    $checkImgs($shop, $u, $i2);
    foreach ($l2 as $l) {
        $allLinks[$l] = $u;
        if (str_starts_with($l, '/product?') && !isset($pages[$l])) { $crawl[] = $l; }
    }
}
foreach ($links as $l) { $allLinks[$l] ??= '/'; }
foreach ($allLinks as $l => $from) {
    if (isset($pages[$l]) || str_starts_with($l, '/api/')) { if (isset($pages[$l])) { $okLinks++; } continue; }
    [$st, , $loc] = $get($abs($shop, $l));
    $authRedirect = in_array($st, [302, 303], true) && preg_match('#^/(account|checkout|orders|wishlist|bag)#', $l) && str_contains($loc, '/login');
    if ($st === 200 || $authRedirect) { $okLinks++; } else { $fails[] = "LINK $st  $l  (on $from)" . ($loc !== '' ? "  -> $loc" : ''); }
}
printf("storefront: %d pages crawled (%d products), %d links OK, %d images OK\n", count($pages), $products, $okLinks, $okImgs);

// ---- ERP admin pages (list from the nav; scratch ERP only)
if ($erp !== null) {
    $layout = (string) @file_get_contents($erpDir . '/app/layout.php');
    if (!preg_match('/function nav_groups.*?\];/s', $layout, $nav)) { preg_match('/function role_panel_links.*?\n}/s', $layout, $nav); } // older ERP copies have no nav_groups()
    preg_match_all("/'([a-z0-9_]+\\.php)'/", $nav[0] ?? '', $m);
    $erpPages = array_values(array_unique($m[1]));
    $cookie = (string) getenv('ERP_CHECK_COOKIE');
    $n = 0;
    foreach ($erpPages as $p) {
        [$st, , $loc, $b] = $get($erp . '/' . $p, $cookie);
        if ($cookie === '' && in_array($st, [301, 302, 303], true) && $loc !== '' && !str_contains($loc, 'login')) { [$st, , $loc, $b] = $get($abs($erp, $loc)); } // an old merged URL moves to its new page first; that one must ask for login
        $ok = $cookie === '' ? (in_array($st, [302, 303], true) && str_contains($loc, 'login')) : ($st === 200 && !str_contains($loc, 'login'));
        if (!$ok || $phpError($b)) { $fails[] = "ERP  $st  $p" . ($loc !== '' ? "  -> $loc" : '') . ($phpError($b) ? '  (PHP error text)' : ''); continue; }
        $n++;
        if ($cookie !== '') { $checkImgs($erp, $p, $parse($b)[1], $cookie); }
    }
    printf("erp: %d of %d nav pages OK (%s)\n", $n, count($erpPages), $cookie === '' ? 'logged out: each must redirect to login' : 'logged in');
}

foreach ($fails as $f) { echo "FAIL $f\n"; }
echo $fails ? count($fails) . " broken\n" : "OK nothing broken\n";
exit($fails ? 1 : 0);
