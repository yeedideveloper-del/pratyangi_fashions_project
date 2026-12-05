<?php
declare(strict_types=1);

// B2 (p9) Figma "Exclusive Offers": one card per live ERP coupon marked "show on home"; home.php hides the section when there are none.
// Claim Offer = copy the code (site.js toast "Code copied"); a coupon without a code links to the listing.
/** @var list<array<string,mixed>> $homeCoupons @var list<array<string,mixed>> $offerProducts */
$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?><div class="YnyroG_exclusiveOffers pf_offers"><h2>Exclusive Offers</h2><div class="YnyroG_offerGrid pf_offerGrid"><?php foreach ($homeCoupons as $c) {
    $mark = match ($c['type'] ?? '') { 'percent' => (int) $c['value'] . '%', 'flat' => '₹' . number_format((float) $c['value']), default => '' };
    $code = (string) ($c['code'] ?? '');
    ?><article class="YnyroG_offerCard pf_offerCard"><span class="YnyroG_offerMark pf_offerMark"><?php if ($mark !== '') { echo $h($mark); } else { ?><img alt="" aria-hidden="true" loading="lazy" width="40" height="40" decoding="async" src="/assets/images/figma/home/offer-party.svg"/><?php } ?></span><h3><?= $h($c['title']) ?></h3><?php if (($c['description'] ?? '') !== '') { ?><p><?= $h($c['description']) ?></p><?php } ?><?php if ($code !== '') { ?><p class="pf_offerCode">Code: <b><?= $h($code) ?></b></p><button type="button" class="pf_offerBtn" data-pf-copy="<?= $h($code) ?>">Claim Offer</button><?php } else { ?><a class="pf_offerBtn" href="<?= $h(\Pratyangi\Web\CatalogLinks::catalogLink()) ?>">Claim Offer</a><?php } ?></article><?php } $pfEmpty = $homeCoupons === [] ? 1 : max(0, 3 - count($homeCoupons)); /* G: never hide the section; the free slots are honest empty cards */ for ($i = 0; $i < $pfEmpty; $i++) { ?><article class="YnyroG_offerCard pf_offerCard pf_offerEmpty"><span class="YnyroG_offerMark pf_offerMark"><?= \Pratyangi\Views\Icons::svg('gift', 30, 1.6) ?></span><h3>New offers on the way</h3><p>Join our circle to hear first.</p><a class="pf_offerBtn" href="#newsletter">Join now</a></article><?php } ?></div><?php if ($offerProducts !== []) { $products = $offerProducts; require __DIR__ . '/products.php'; /* SF22: real ERP offer prices */ } ?></div>
