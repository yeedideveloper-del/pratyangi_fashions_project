<?php
declare(strict_types=1);

use Pratyangi\Views\CatalogHtml;
use Pratyangi\Views\View;
use Pratyangi\Web\HeaderAccount;

/** @var HeaderAccount|null $account the signed-in visitor for the header, or null */
/** @var string $checkoutHref "/checkout" when signed in, "/login?next=/checkout" when signed out (the web's link rule) */
/** @var list<array<string,mixed>>|null $recommended up to four in-stock products, or null when the catalogue cannot be read */
$account = $account ?? null;
$img = static fn (string $file, int $size): string => '<img alt="" aria-hidden="true" loading="lazy" width="' . $size . '" height="' . $size . '" decoding="async" data-nimg="1" style="color:transparent" src="/assets/images/figma/' . $file . '"/>';
// BagView of the web (the real-store variant): the lines, the totals and the notices are drawn by public/assets/bag-page.js from the saved bag and the catalogue.
?><main class="BpPmcW_page" data-pf-bag-page="bag" data-pf-image-base="<?= View::e(\Pratyangi\Catalog\ProductImage::base()) ?>" data-checkout-href="<?= View::e($checkoutHref) ?>"><?php require dirname(__DIR__) . '/partials/header.php'; ?><section class="BpPmcW_bag" aria-labelledby="bag-title"><nav class="pf_crumb" aria-label="Breadcrumb"><a href="/">Home</a><?= \Pratyangi\Views\Icons::svg('chevron-right', 14) ?><span aria-current="page">My Bag</span></nav><div class="BpPmcW_intro"><div class="BpPmcW_titleRow"><h1 id="bag-title">My Bag <span data-pf="title-count">(0 items)</span></h1><a class="BpPmcW_continue" href="/new-arrivals"><?= $img('arrow-left.svg', 20) ?>Continue Shopping</a></div><p data-pf="bag-lead"></p></div><div data-pf="bag-notices"></div><div class="BpPmcW_layout"><div class="BpPmcW_items" data-pf="bag-items"><div class="BpPmcW_item pf_skelRow" aria-hidden="true"><div class="BpPmcW_photo pf_skel"></div><span class="pf_skel pf_skelLine"></span><span class="pf_skel pf_skelLine pf_skelShort"></span></div></div><div class="BpPmcW_panels"><div class="BpPmcW_summary" style="display:none"><h2>Order Summary</h2><dl class="BpPmcW_breakdown"><div><dt data-pf="subtotal-label">Subtotal (0 items)</dt><dd data-pf="subtotal">₹0</dd></div><div data-pf="tax-row" hidden><dt>GST included</dt><dd data-pf="tax">₹0</dd></div><div><dt>Shipping</dt><?= \Pratyangi\Views\ShopInfo::shippingCell() ?></div></dl><?php require dirname(__DIR__) . '/partials/pincode.php'; /* v54: Delivers to ... */ ?><hr/><div class="BpPmcW_total"><span class="pf_totalLabel"><span data-pf="total-label">Total</span><small>incl. all taxes</small></span><strong data-pf="total">₹0</strong></div><div data-pf="total-note"></div><button type="button" class="BpPmcW_checkout" data-pf="checkout-slot" disabled="">Proceed to Checkout<?= $img('checkout-arrow.svg', 27) ?></button><div class="BpPmcW_assurance"><p class="BpPmcW_secure"><?= $img('lock-keyhole.svg', 18) ?>Secure checkout</p><p>100% Secure Payments with Razorpay</p></div></div><?php if (true) { /* P7: always shown (Figma); off or unknown = "This code isn't valid." */ ?><div class="BpPmcW_summary pf_bagCoupon"><?php require dirname(__DIR__) . '/partials/coupon_box.php'; ?></div><?php } ?></div></div></section><section class="BpPmcW_recommended" aria-labelledby="recommended-title"><div class="BpPmcW_recommendedIntro"><h2 id="recommended-title">You May Also Like</h2><p>Complete your look with these beautiful sarees</p></div><?php
if ($recommended === null) {
    echo CatalogHtml::note(CatalogHtml::UNAVAILABLE, true, true);
} else {
    echo $recommended === [] ? '<div class="BpPmcW_recommendedGrid"></div>' : View::render('partials/products', ['products' => $recommended, 'catalogError' => false, 'gridClass' => 'BpPmcW_recommendedGrid']);
}
?></section><?php $pfWhyRealOnly = true; /* p14: no "Coming soon" cards on the bag */ require dirname(__DIR__) . '/partials/why.php'; require dirname(__DIR__) . '/partials/footer.php'; ?></main>
