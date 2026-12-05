<?php
declare(strict_types=1);

// LOGO1 / v42: builds every logo picture from public/assets/images/brand/logo_v42.png (the CEO's logo, left untouched; logo-full.png stays for rollback).
// Run: php tools/logo_build.php
// - trims the fully transparent margins exactly (every pixel with any opacity is kept), colours untouched, never stretched
// - logo-v42-<h>.webp/.png: the header/footer lockup fitted INSIDE the approved boxes (phone 155x44, desktop 197x56, at 1x/2x/3x); the
//   new logo is wider than the box, so it fills the width and is shorter (centred in the box by CSS)
// - email-logo.png: fitted inside the old 2x mail box (929x264)
// - favicon-32.png, favicon.ico, apple-touch-icon.png (180), icon-192.png, icon-512.png (also the OG image): the emblem (left part, up to the
//   first fully transparent column gap) fitted in a transparent square
if (!extension_loaded('gd') || !function_exists('imagewebp')) {
    fwrite(STDERR, "needs GD with WebP\n");
    exit(1);
}
$pub = dirname(__DIR__) . '/public/';
$dir = $pub . 'assets/images/brand/';
$src = imagecreatefrompng($dir . 'logo_v42.png');

$trimBox = static function (\GdImage $im, int $x0, int $x1): array {
    [$minX, $minY, $maxX, $maxY] = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
    for ($y = 0, $h = imagesy($im); $y < $h; $y++) {
        for ($x = $x0; $x <= $x1; $x++) {
            if (((imagecolorat($im, $x, $y) >> 24) & 127) < 127) {
                $minX = min($minX, $x); $maxX = max($maxX, $x); $minY = min($minY, $y); $maxY = max($maxY, $y);
            }
        }
    }
    return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
};
$crop = static function (\GdImage $im, array $b): \GdImage {
    $out = imagecreatetruecolor($b[2], $b[3]);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagecopy($out, $im, 0, 0, $b[0], $b[1], $b[2], $b[3]);
    return $out;
};
// fits $im inside a $bw x $bh box keeping its ratio; $pad = true gives a canvas of exactly the box (transparent, centred)
$fit = static function (\GdImage $im, int $bw, int $bh, bool $pad = false): \GdImage {
    $s = min($bw / imagesx($im), $bh / imagesy($im));
    $w = max(1, (int) round(imagesx($im) * $s));
    $h = max(1, (int) round(imagesy($im) * $s));
    $out = imagecreatetruecolor($pad ? $bw : $w, $pad ? $bh : $h);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $im, $pad ? intdiv($bw - $w, 2) : 0, $pad ? intdiv($bh - $h, 2) : 0, 0, 0, $w, $h, imagesx($im), imagesy($im));
    return $out;
};

$full = $crop($src, $trimBox($src, 0, imagesx($src) - 1));
echo 'lockup ' . imagesx($full) . 'x' . imagesy($full) . "\n";
// the header/footer show logo_v42.png itself (ShopInfo::lockup); only the email picture and the favicons are made here
$mail = $fit($src, 929, 264);
imagepng($mail, $dir . 'email-logo.png', 9);
printf("email-logo.png: %dx%d\n", imagesx($mail), imagesy($mail));

// the emblem: columns from the left until the first run of 8+ fully transparent columns
$gap = 0;
for ($x = 0, $seen = false, $W = imagesx($full), $H = imagesy($full); $x < $W; $x++) {
    $empty = true;
    for ($y = 0; $y < $H && $empty; $y++) {
        $empty = ((imagecolorat($full, $x, $y) >> 24) & 127) === 127;
    }
    $seen = $seen || !$empty;
    $gap = $empty && $seen ? $gap + 1 : 0;
    if ($gap >= 8) {
        break;
    }
}
$emblem = $crop($full, $trimBox($full, 0, $x - $gap));
echo 'emblem ' . imagesx($emblem) . 'x' . imagesy($emblem) . "\n";
foreach (['favicon-32.png' => 32, 'apple-touch-icon.png' => 180, 'icon-192.png' => 192, 'icon-512.png' => 512] as $file => $px) {
    imagepng($fit($emblem, $px, $px, true), $pub . $file, 9);
    echo "$file {$px}x{$px}\n";
}
// favicon.ico = one 32px PNG inside an ICO header (every current browser reads PNG-in-ICO)
$png = file_get_contents($pub . 'favicon-32.png');
file_put_contents($pub . 'favicon.ico', pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 32, 32, 0, 0, 1, 32, strlen($png), 22) . $png);
echo "favicon.ico\n";
