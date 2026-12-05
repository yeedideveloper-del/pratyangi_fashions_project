<?php
declare(strict_types=1);

use Pratyangi\Views\View;

/** @var string $title */
/** @var string $content already-rendered, already-escaped page body */
// Optional: the page description, the compiled stylesheets (file names under /assets/css) and the page scripts (file names under /assets).
$description = $description ?? 'Discover heirloom Indian sarees, festive wear, and timeless occasion dressing at Pratyangi Fashions.';
$styles = $styles ?? (\Pratyangi\Views\ShopInfo::demoUi() ? ['1_e1s2q5g68a2.css', '31pkxlgg4o4yb.css', '3wh3hbs4o_ca8.css', 'demo.css'] : ['1_e1s2q5g68a2.css', '31pkxlgg4o4yb.css', '3wh3hbs4o_ca8.css']); // demo.css: the Preview pill
$scripts = $scripts ?? ['site.js'];
$links = '';
foreach ($styles as $style) {
    $links .= '<link rel="stylesheet" href="' . View::e(View::asset('/assets/css/' . $style)) . '"/>';
}
if (\Pratyangi\Views\ShopInfo::aiTryOn() && (str_contains($content, 'pf_heroBtn') || str_contains($content, 'data-pf-try'))) {
    $scripts[] = 'tryon.js'; // p26: home and product page
}
$tags = '';
foreach (array_merge($scripts, in_array('cookies.js', $scripts, true) ? [] : ['cookies.js']) as $script) { // the cookie notice is on every page
    $tags .= '<script defer src="' . View::e(View::asset('/assets/' . $script)) . '"></script>';
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"/><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"/><title><?= View::e($title) ?></title><meta name="description" content="<?= View::e($description) ?>"/><?= $meta ?? '' /* trusted HTML: CatalogPages::shareMeta escapes every value */ ?><?php if (!str_contains($meta ?? '', 'og:title') && !($noindex ?? false)) { /* SEO37: default share tags; no 1200x630 brand picture exists yet, so the 512px logo + summary card */ $site = \Pratyangi\Views\ShopInfo::siteUrl(); foreach (['og:type' => 'website', 'og:site_name' => 'Pratyangi Fashions', 'og:title' => $title, 'og:description' => $description, 'og:url' => $site . View::$path, 'og:image' => $site . '/icon-512.png'] as $k => $v) { ?><meta property="<?= $k ?>" content="<?= View::e($v) ?>"/><?php } foreach (['twitter:card' => 'summary', 'twitter:title' => $title, 'twitter:description' => $description, 'twitter:image' => $site . '/icon-512.png'] as $k => $v) { ?><meta name="<?= $k ?>" content="<?= View::e($v) ?>"/><?php } } ?><?= ($noindex ?? false) ? '<meta name="robots" content="noindex"/>' : '' ?><link rel="icon" href="/favicon.ico" sizes="32x32"/><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png"/><link rel="icon" type="image/png" sizes="192x192" href="/icon-192.png"/><link rel="icon" type="image/png" sizes="512x512" href="/icon-512.png"/><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png"/><link rel="preload" href="/assets/fonts/poppins-latin-400.woff2" as="font" type="font/woff2" crossorigin/><link rel="preload" href="/assets/fonts/playfair-display-latin-var.woff2" as="font" type="font/woff2" crossorigin/><?= $links ?><link rel="stylesheet" href="<?= View::e(View::asset('/assets/site.css')) ?>"/><?= $tags ?></head>
<body>
<?= $content ?>
<?php require __DIR__ . '/partials/cookie_bar.php'; ?></body></html>
