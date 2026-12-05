<?php
declare(strict_types=1);

// No database, no network (needs GD). Run: tools\run_db.ps1 -Only profile_photo_test
// UI8-F: the profile photo store refuses a bad type, a too-big body and a fake image; it re-encodes (no EXIF, at most 512 px, JPEG);
// GET /account/photo serves only the signed-in customer's own photo (another customer's = 404); the API needs Origin and a session.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Auth\ProfilePhoto;
use Pratyangi\Http\ApiException;

$t = new TestCase('profile_photo_test');
if (!ProfilePhoto::available()) {
    echo "GD is not loaded: enable extension=gd in php.ini\n";
    exit(1);
}
$dir = Tmp::dir('pf_photo_');
$photos = new ProfilePhoto($dir);
$jpeg = static function (int $w, int $h, string $extra = ''): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 128, 0, 32));
    ob_start();
    imagejpeg($im);
    $bytes = (string) ob_get_clean();
    // an APP1 "Exif" segment right after SOI, as a camera writes it
    return $extra === '' ? $bytes : substr($bytes, 0, 2) . "\xFF\xE1" . pack('n', strlen($extra) + 8) . "Exif\0\0" . $extra . substr($bytes, 2);
};
$refused = static function (callable $fn): int {
    try {
        $fn();
    } catch (ApiException $e) {
        return $e->status;
    }
    return 0;
};

$t->test('bad type, too big, fake image and empty body are refused; nothing is stored', function () use ($t, $photos, $refused, $dir): void {
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    $t->same(422, $refused(fn () => $photos->save(7, $gif)), 'GIF refused');
    $t->same(422, $refused(fn () => $photos->save(7, "\xFF\xD8\xFF<?php echo 1; ?>")), 'fake JPEG (header only) refused');
    $t->same(422, $refused(fn () => $photos->save(7, '<svg xmlns="http://www.w3.org/2000/svg"/>')), 'SVG refused');
    $t->same(413, $refused(fn () => $photos->save(7, str_repeat('x', ProfilePhoto::MAX_BYTES + 1))), 'over 2 MB refused');
    $t->same(413, $refused(fn () => $photos->save(7, '')), 'empty refused');
    $t->same(false, is_file($dir . '/7.jpg'), 'no file written');
});

$t->test('a good photo is re-encoded: JPEG, at most 512 px, EXIF gone; remove deletes it', function () use ($t, $photos, $jpeg, $dir): void {
    $photos->save(7, $jpeg(1200, 900, 'SECRET-GPS-48.85N'));
    $out = (string) file_get_contents($dir . '/7.jpg');
    $info = getimagesizefromstring($out);
    $t->same(IMAGETYPE_JPEG, $info[2]);
    $t->same([512, 512], [$info[0], $info[1]], 'SF13B: centre square, 512 px');
    $t->same(false, str_contains($out, 'SECRET-GPS') || str_contains($out, "Exif\0\0"), 'no EXIF in the stored file');
    $t->ok(str_starts_with((string) $photos->url(7), '/account/photo?v='), 'url with a version');
    $photos->remove(7);
    $t->same(null, $photos->url(7), 'removed');
});

$t->test('GET /account/photo: the owner gets image/jpeg (private), another customer and a signed-out visitor get 404', function () use ($t, $photos, $jpeg, $dir): void {
    $photos->save(7, $jpeg(40, 40));
    $who = null;
    $app = Helpers::app(Helpers::config(['PHOTO_DIR' => $dir]));
    $shop = (new ReflectionProperty($app, 'shopPages'))->getValue($app);
    (new ReflectionProperty($shop, 'sessionLookup'))->setValue($shop, static function (string $token) use (&$who): ?array { return $who; });
    $get = fn (): \Pratyangi\Http\Response => $app->handle(Helpers::request('GET', '/account/photo', ['Cookie' => 'pf_session=abc']));
    $who = ['id' => 7, 'name' => 'Asha Rao', 'email' => 'asha@example.com'];
    $r = $get();
    $t->same(200, $r->status());
    $t->same('image/jpeg', explode(';', (string) $r->header('Content-Type'))[0]);
    $t->contains('private', (string) $r->header('Cache-Control'));
    $t->contains('Update profile photo', $app->handle(Helpers::request('GET', '/account', ['Cookie' => 'pf_session=abc']))->body(), 'the pencil shows with GD');
    $who = ['id' => 8, 'name' => 'Ravi', 'email' => 'ravi@example.com'];
    $t->same(404, $get()->status(), 'another customer: 404, never the owner\'s photo');
    $who = null;
    $t->same(404, $app->handle(Helpers::request('GET', '/account/photo'))->status(), 'signed out: 404');
});

$t->test('API: no Origin = 403 (CSRF), signed out = 401; the photo route is rate limited', function () use ($t, $jpeg, $dir): void {
    $app = Helpers::app(Helpers::config(['PHOTO_DIR' => $dir]));
    $t->same(403, $app->handle(Helpers::request('POST', '/api/v1/auth/profile/photo', [], $jpeg(10, 10)))->status(), 'no Origin');
    $t->same(401, $app->handle(Helpers::request('POST', '/api/v1/auth/profile/photo', ['Origin' => Helpers::ORIGIN], $jpeg(10, 10)))->status(), 'signed out');
    $t->same(401, $app->handle(Helpers::request('DELETE', '/api/v1/auth/profile/photo', ['Origin' => Helpers::ORIGIN]))->status(), 'signed out delete');
    $t->same([10, 3600, false], \Pratyangi\Http\RateLimiter::BUCKETS['photo']);
});

exit($t->finish());
