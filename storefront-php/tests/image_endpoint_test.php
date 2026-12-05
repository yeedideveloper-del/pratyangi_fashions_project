<?php
declare(strict_types=1);

// No database, no network. PX1: GET /img — allowed src ok, unknown src 404, bad width snaps, cache hit, 304 on ETag, fallback redirect without GD.
if (!extension_loaded('gd') && getenv('PF_IMG_TEST_CHILD') === false) {
    // GD is off in the default php.ini here: run this file again with it on (the endpoint's own fallback is tested with gd: false)
    $p = proc_open([PHP_BINARY, '-d', 'extension=gd', __FILE__], [['file', 'php://stdin', 'r'], ['file', 'php://stdout', 'w'], ['file', 'php://stderr', 'w']], $pipes, null, ['PF_IMG_TEST_CHILD' => '1'] + getenv());
    exit(is_resource($p) ? proc_close($p) : 1);
}
require __DIR__ . '/lib/TestCase.php';
require dirname(__DIR__) . '/app/bootstrap.php';

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Http\Request;
use Pratyangi\Web\ImageEndpoint;

$t = new TestCase('image_endpoint_test');
if (!extension_loaded('gd') || !function_exists('imagewebp')) {
    $t->skip('GD with WebP is not available to PHP here');
    exit($t->finish());
}
$root = sys_get_temp_dir() . '/pf_img_' . bin2hex(random_bytes(4));
mkdir($root . '/public/assets/images', 0775, true);
$png = static function (int $w, int $h): string {
    $i = imagecreatetruecolor($w, $h);
    imagefill($i, 0, 0, imagecolorallocate($i, 200, 150, 60));
    ob_start();
    imagepng($i);
    return (string) ob_get_clean();
};
file_put_contents($root . '/public/assets/images/a.png', $png(1000, 1500));
ProductImage::init('http://erp.test');
$fetches = 0;
$erp = ['uploads/products/p_4657c95d7f9a210d7c8b02de.png' => $png(800, 1200)];
$fetch = static function (string $url) use (&$fetches, $erp): ?string {
    $fetches++;
    return $erp[substr($url, strlen('http://erp.test/'))] ?? null;
};
$mk = static fn (?bool $gd = null): ImageEndpoint => new ImageEndpoint($root . '/public', $root . '/cache', static fn (): array => array_keys($erp), null, $gd, $fetch);
$get = static fn (ImageEndpoint $e, array $q, array $h = ['Accept' => 'image/avif,image/webp,*/*']) => $e->handle(new Request('GET', '/img?' . http_build_query($q), $h));

$t->test('allowed sources: an ERP catalogue picture and an /assets picture, resized to WebP, ratio kept', function () use ($t, $mk, $get): void {
    $r = $get($mk(), ['src' => 'uploads/products/p_4657c95d7f9a210d7c8b02de.png', 'w' => 320]);
    $t->same(200, $r->status());
    $t->same('image/webp', $r->header('Content-Type'));
    $s = getimagesizefromstring($r->body());
    $t->same([320, 480], [$s[0], $s[1]], 'ratio 2:3 kept');
    $t->same('Accept', $r->header('Vary'));
    $t->contains('max-age=2592000', (string) $r->header('Cache-Control'));
    $t->contains('immutable', (string) $r->header('Cache-Control'), 'a hashed ERP name never changes');
    $r = $get($mk(), ['src' => '/assets/images/a.png', 'w' => 480]);
    $t->same(200, $r->status());
    $t->same(480, getimagesizefromstring($r->body())[0]);
});

$t->test('no upscaling; JPEG when the browser does not take WebP', function () use ($t, $mk, $get): void {
    $r = $get($mk(), ['src' => 'uploads/products/p_4657c95d7f9a210d7c8b02de.png', 'w' => 1280]);
    $t->same(800, getimagesizefromstring($r->body())[0], 'the original is 800 wide');
    $r = $get($mk(), ['src' => '/assets/images/a.png', 'w' => 160], ['Accept' => 'image/png,*/*']);
    $t->same('image/jpeg', $r->header('Content-Type'));
});

$t->test('unknown or dangerous src = 404, nothing fetched', function () use ($t, $mk, $get, &$fetches): void {
    $before = $fetches;
    foreach (['uploads/products/not-in-catalogue.png', 'https://evil.example/x.png', '//evil.example/x.png', 'http://127.0.0.1/admin', '/assets/images/../../config.local.php',
        '/assets/site.css', '/assets/images/missing.png', '', 'file:///etc/passwd', '/etc/passwd'] as $src) {
        $t->same(404, $get($mk(), ['src' => $src, 'w' => 320])->status(), $src);
    }
    $t->same($before, $fetches, 'no request left the server');
});

$t->test('a bad width snaps to the nearest allowed one', function () use ($t, $mk, $get): void {
    $t->same([160, 160, 320, 480, 960, 1280, 1280], array_map([ImageEndpoint::class, 'snap'], [0, 100, 300, 500, 900, 1281, 99999]));
    $r = $get($mk(), ['src' => '/assets/images/a.png', 'w' => 333]);
    $t->same(320, getimagesizefromstring($r->body())[0]);
});

$t->test('second request = cache hit (no fetch); 304 on the ETag', function () use ($t, $mk, $get, &$fetches): void {
    $q = ['src' => 'uploads/products/p_4657c95d7f9a210d7c8b02de.png', 'w' => 640];
    $first = $get($mk(), $q);
    $after = $fetches;
    $second = $get($mk(), $q);
    $t->same($after, $fetches, 'served from the cache');
    $t->same($first->body(), $second->body());
    $r = $get($mk(), $q, ['Accept' => 'image/webp', 'If-None-Match' => (string) $first->header('ETag')]);
    $t->same(304, $r->status());
    $t->same('', $r->body());
});

$t->test('GD off or the original unreadable: 302 to the original picture, never a broken image', function () use ($t, $mk, $get, $root): void {
    $r = $get($mk(false), ['src' => 'uploads/products/p_4657c95d7f9a210d7c8b02de.png', 'w' => 320]);
    $t->same(302, $r->status());
    $t->same('http://erp.test/uploads/products/p_4657c95d7f9a210d7c8b02de.png', $r->header('Location'));
    $broken = new ImageEndpoint($root . '/public', $root . '/cache2', static fn (): array => ['uploads/products/gone.png'], null, true, static fn (): ?string => null);
    $r = $get($broken, ['src' => 'uploads/products/gone.png', 'w' => 320]);
    $t->same(302, $r->status());
    $t->same('/assets/figma/model-1.webp', $r->header('Location')); // SF1b/SF24: an unreadable original goes to the Figma model photo, not the broken original
});
exit($t->finish());
