<?php
declare(strict_types=1);

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Views\View;
use Pratyangi\Web\CatalogLinks;
use Pratyangi\Web\CatalogPages;

/** @var list<array<string,mixed>> $products */
/** @var bool $catalogError */
// Optional (the New Arrivals listing): $gridClass, $listing = true adds the data-* values the filters read, $shown = sku => true for the cards on the first page (the others are hidden).
$gridClass = $gridClass ?? 'YnyroG_productGrid';
$listing = $listing ?? false;
$shown = $shown ?? null;
// PX1: the first $eagerFirst cards are above the fold (listing pages): their pictures load first; the rest lazily
$eagerFirst = $eagerFirst ?? 0;
$pfShown = 0;
$pfRatings = CatalogPages::ratings(); // REV-1: approved reviews only; empty with REVIEWS_ENABLED=false
// Mirrors the web's ProductCard / CatalogState markup (class names from the built CSS).

if ($catalogError) {
    ?><div class="GSLLNW_note" role="alert"><p>Products are being updated. Please try again in a moment.</p></div><?php
} elseif ($products === []) {
    ?><div class="GSLLNW_note"><p>No products are available right now. Please check back soon.</p></div><?php
} else {
    ?><div class="<?= View::e($gridClass) ?>"<?= $listing ? ' data-pf="grid"' : '' ?>><?php
    foreach ($products as $p) {
        $name = (string) $p['name'];
        $inStock = (bool) $p['inStock'];
        $left = (int) $p['availableQuantity'];
        $href = CatalogLinks::productHref((string) $p['sku']);
        $incl = View::incl($p); // FIX2: price incl. GST; null = "Price on request"
        $attrs = '';
        if ($listing) {
            $attrs = ' data-price="' . View::e($incl ?? 0) . '" data-category="' . View::e($p['category'] ?? 'Other') . '" data-fabric="' . View::e($p['fabric'] ?? '')
                . '" data-color="' . View::e(implode('|', \Pratyangi\Catalog\Colours::names($p))) . '" data-instock="' . ($inStock ? '1' : '0') . '"'
                . ($shown !== null && !isset($shown[$p['sku']]) ? ' hidden=""' : '');
        }
        // what the quick-view dialog shows (site.js reads these), the same wording as the product page
        $qv = ' data-qv-sku="' . View::e($p['sku']) . '" data-qv-name="' . View::e($name) . '" data-qv-price="' . View::e($incl === null ? 'Price on request' : View::rs($incl)) . '" data-qv-mrp="' . View::e($incl !== null && $p['mrp'] > $incl ? View::rs($p['mrp']) : '') . '" data-qv-tax="' . ($incl === null ? '' : 'Inclusive of all taxes') . '" data-qv-size="' . View::e($p['size'] ?? '') . '" data-qv-sub="' . View::e(CatalogPages::subtitle($p)) . '" data-qv-stock="' . View::e(!$inStock ? 'Out of stock' : ($left > 0 && $left <= CatalogPages::LOW_STOCK_AT ? 'Only ' . $left . ' left' : 'In stock')) . '" data-qv-instock="' . ($inStock && $incl !== null ? '1' : '0') . '" data-qv-img="' . View::e(ProductImage::resized($p['imagePath'] ?? null)) . '" data-qv-href="' . View::e($href) . '" data-qv-sizes="' . View::e(\Pratyangi\Catalog\Variants::attr($p)) . '"';
        ?><article class="JEjkwq_card<?= $inStock ? '' : ' pf_out' ?>"<?= $attrs . $qv ?>><div class="JEjkwq_photo"><a class="JEjkwq_photoLink" href="<?= View::e($href) ?>"><img alt="<?= View::e($name) ?>" <?= ProductImage::attrs($p['imagePath'] ?? null, '(max-width: 767px) 50vw, (max-width: 1199px) 33vw, 25vw', $pfShown++ < $eagerFirst, null, null, (string) $p['sku']) ?> style="position:absolute;height:100%;width:100%;left:0;top:0;right:0;bottom:0;color:transparent"/><?php if (isset($pfRatings[(string) $p['sku']])) { [$pfAvg, $pfN] = $pfRatings[(string) $p['sku']]; /* REV-1: over the photo, so the card never moves */ ?><span class="pf_cardRating" role="img" aria-label="Rated <?= $pfAvg ?> out of 5 from <?= $pfN ?> review<?= $pfN === 1 ? '' : 's' ?>"><b aria-hidden="true">★</b> <?= $pfAvg ?> <small>(<?= $pfN ?>)</small></span><?php } ?></a><div class="JEjkwq_actions"><button type="button" class="JEjkwq_actionBtn" data-pf="wish" data-sku="<?= View::e($p['sku']) ?>" aria-pressed="false" aria-label="Add to wishlist"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-heart"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"></path></svg></button><button type="button" class="JEjkwq_actionBtn" data-pf="quick-view" aria-haspopup="dialog" aria-label="Quick view"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-eye"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div><?php if (!$inStock) { ?><span class="JEjkwq_soldOutBadge">Sold out</span><?php } elseif ($incl === null) { // FIX2: no tax rate, nothing to sell
            } else { // UI9: an out-of-stock card has one indicator, the badge above; no second "Out of stock" button ?><button type="button" class="JEjkwq_addToCart" data-pf="add-to-bag" data-sku="<?= View::e(\Pratyangi\Catalog\Colours::key((string) $p['sku'], \Pratyangi\Catalog\Colours::pick($p['colours'] ?? [])['id'] ?? null)) /* SF1: the cover colour */ ?>" aria-label="<?= View::e('Add ' . $name . ' to cart') ?>">Add to cart</button><?php } ?></div><div class="JEjkwq_meta"><h3><a href="<?= View::e($href) ?>"><?= View::e($name) ?></a></h3><p class="JEjkwq_priceRow"><?php if ($incl === null) { ?><span>Price on request</span><?php } else { ?><span><?= View::e(View::rs($incl)) ?></span><?php if ($inStock && $p['mrp'] > $incl) { ?><del><?= View::e(View::rs($p['mrp'])) ?></del><?php } ?><small class="pf_incl">Inclusive of all taxes</small><?php } ?></p><?php $cs = $p['colours'] ?? []; if (count($cs) > 1) { // SF1: up to 5 colour dots, then "+n" ?><p class="pf_swatches" aria-label="<?= View::e(count($cs) . ' colours') ?>"><?php foreach (array_slice($cs, 0, 5) as $c) { ?><span class="pf_swatch<?= $c['hex'] === null ? ' pf_swatchMulti' : '' ?>"<?= $c['hex'] === null ? '' : ' style="background:' . View::e($c['hex']) . '"' ?> title="<?= View::e($c['name']) ?>"></span><?php } ?><?php if (count($cs) > 5) { ?><small>+<?= count($cs) - 5 ?></small><?php } ?></p><?php } ?><?php if ($inStock && $left > 0 && $left <= 3) { ?><p class="JEjkwq_lowStock">Only <?= View::e($left) ?> left</p><?php } ?></div></article><?php
    }
    ?></div><?php
}
