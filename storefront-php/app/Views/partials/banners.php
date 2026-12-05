<?php
declare(strict_types=1);

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Views\View;
use Pratyangi\Web\CatalogLinks;

/** @var list<array{title:string,imageDesktop:string,imageMobile:string,linkType:string,linkValue:string}> $banners active ERP banners, in order */
// STORE16: homepage banners: a swipe strip (scroll-snap, no script); the mobile picture (4:5) up to 600px, the desktop one (16:9) above. Nothing when there are none.
if (($banners ?? []) === []) {
    return;
}
?><section class="pf_bannerSection" aria-label="Featured"><div class="pf_banners" tabindex="0"><?php foreach ($banners as $i => $b) {
    $href = $b['linkType'] === 'product' ? CatalogLinks::productHref($b['linkValue']) : '/collection/' . CatalogLinks::slug($b['linkValue']);
    ?><a class="pf_banner" href="<?= View::e($href) ?>"><picture><source media="(max-width: 600px)" srcset="<?= View::e(ProductImage::resized($b['imageMobile'], 640)) ?>"/><img src="<?= View::e(ProductImage::resized($b['imageDesktop'], 1280)) ?>" alt="<?= View::e($b['title']) ?>" width="1600" height="900"<?= $i === 0 ? ' fetchpriority="high"' : ' loading="lazy" decoding="async"' ?>/></picture></a><?php
} ?></div></section>
