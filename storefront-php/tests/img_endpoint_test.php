<?php
declare(strict_types=1);

// SF1b: GET /img with a fake ERP. No database, no server. Run: tools\run_db.ps1 -Only img_endpoint_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Web\ImageEndpoint;

$t = new TestCase('img_endpoint_test');
$cache = (getenv('PF_TMP_DIR') ?: 'E:/Testing fashion store/.tmp') . '/pf_img_' . getmypid();
ProductImage::init('http://erp.test');
$pic = static function (string $type): string {
    $im = imagecreatetruecolor(400, 500);
    imagefill($im, 0, 0, imagecolorallocate($im, 120, 30, 40));
    ob_start();
    $type === 'webp' ? imagewebp($im) : imagejpeg($im);
    return (string) ob_get_clean();
};
$files = ['http://erp.test/uploads/products/old.jpg' => $pic('jpeg'), 'http://erp.test/uploads/products/p_0123456789abcdef0123.webp' => $pic('webp'),
    'http://erp.test/uploads/products/odd.webp' => 'RIFF....WEBPVP8 not really decodable bytes'];
$asked = [];
$listed = ['uploads/products/old.jpg', 'uploads/products/p_0123456789abcdef0123.webp', 'uploads/products/gone.webp'];
$ep = new ImageEndpoint(dirname(__DIR__) . '/public', $cache, static fn (): array => $listed, null, null,
    static function (string $url) use ($files, &$asked): ?string { $asked[] = $url; return $files[$url] ?? null; });
$get = static fn (string $src, int $w = 160, string $accept = 'image/webp,*/*') => $ep->handle(Helpers::request('GET', '/img?src=' . rawurlencode($src) . '&w=' . $w, ['Accept' => $accept]));

try {
    $t->test('jpg and webp ERP photos are resized (160 and 960), webp when the browser takes it', function () use ($t, $get): void {
        foreach (['uploads/products/old.jpg', 'uploads/products/p_0123456789abcdef0123.webp'] as $src) {
            foreach ([160, 960] as $w) {
                $r = $get($src, $w);
                $t->same([200, 'image/webp'], [$r->status(), $r->header('Content-Type')], $src . ' ' . $w);
                $t->same(min($w, 400), getimagesizefromstring($r->body())[0], 'width, never upscaled');
            }
        }
        $t->same('image/jpeg', $get('uploads/products/p_0123456789abcdef0123.webp', 160, 'image/jpeg')->header('Content-Type'), 'no webp in Accept: jpeg');
        $t->ok(str_contains((string) $get('uploads/products/p_0123456789abcdef0123.webp')->header('Cache-Control'), 'immutable'), 'hashed name: immutable cache');
    });

    $t->test('a listed photo the ERP no longer has: "No photo" placeholder, not a broken image', function () use ($t, $get): void {
        $r = $get('uploads/products/gone.webp');
        $t->same([302, ImageEndpoint::NO_PHOTO], [$r->status(), $r->header('Location')]);
        $t->ok(is_file(dirname(__DIR__) . '/public' . ImageEndpoint::NO_PHOTO), 'the placeholder file exists');
    });

    $t->test('SF2/SF24: a product with no photo gets a Figma model photo (resized), never a sample product picture', function () use ($t, $get): void {
        $t->same(ImageEndpoint::NO_PHOTO, ProductImage::PLACEHOLDER);
        $t->same('/assets/figma/model-1.webp', ProductImage::PLACEHOLDER);
        $t->same('/img?src=' . rawurlencode(ImageEndpoint::NO_PHOTO) . '&w=640', ProductImage::resized(null));
        $t->same('/img?src=' . rawurlencode(\pf_placeholder_img('SKU-X')) . '&w=640', ProductImage::resized(null, 640, 'SKU-X'), 'the slot picks the model photo');
        $r = $get(ProductImage::PLACEHOLDER, 640);
        $t->same([200, 'image/webp'], [$r->status(), $r->header('Content-Type')]);
        $info = getimagesizefromstring($r->body());
        $t->ok(is_array($info) && $info[0] === 640, 'the model photo is resized to 640 wide');
        $t->same(404, $get('/assets/figma/../../app/Config.php', 640)->status(), 'no climbing out of /assets/figma');
        foreach (['site.js', 'bag-page.js'] as $js) {
            $t->ok(!str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/' . $js), 'reference/product-1'), $js . ' has no sample-picture fallback');
        }
    });

    $t->test('path traversal, other hosts, schemes and unlisted paths are refused without asking the ERP', function () use ($t, $get, &$asked): void {
        $asked = [];
        foreach (['uploads/products/../config.php', '../uploads/products/old.jpg', 'uploads/products/./old.jpg', '//evil.example/x.jpg', 'http://evil.example/x.jpg',
            'uploads\\products\\old.jpg', 'uploads/products/unlisted.webp', '/assets/images/../../index.php', ''] as $src) {
            $t->same(404, $get($src)->status(), $src);
        }
        $t->same([], $asked, 'the ERP was never asked');
    });
} finally {
    if (is_dir($cache)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($cache);
    }
}

$t->test('SF21 3: Recently viewed / You May Also Like use the /img key of the photo (the ERP path), never the full ERP URL ("No photo")', function () use ($t): void {
    $app = Helpers::app();
    ProductImage::init('http://erp.test'); // after the app (it inits from its config): pictures load from an ERP
    $html = $app->handle(Helpers::request('GET', '/product?sku=MOCK-SAR-001'))->body();
    $t->ok(preg_match('/data-rv-img="([^"]+)"/', $html, $m) === 1, 'recently viewed seed');
    $src = html_entity_decode($m[1] ?? '');
    $t->ok(str_starts_with($src, '/img?src=') && !str_contains($src, 'no-photo') && !str_contains(rawurldecode($src), '://'), 'real /img key: ' . $src);
    preg_match_all('/<section class="pf_related"[^>]*>.*?<\/section>/s', $html, $rel);
    foreach ($rel[0] as $sec) {
        $t->ok(!str_contains(rawurldecode($sec), 'src=http'), 'related cards: no full ERP URL as the key');
    }
    $t->same(ProductImage::resized('uploads/products/mock-sar-001.jpg', 480), $src, 'the same picture the grid card uses');
    ProductImage::init(null);
});

exit($t->finish());
