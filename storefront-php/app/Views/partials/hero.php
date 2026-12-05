<?php
declare(strict_types=1);
use Pratyangi\Views\Icons;
use Pratyangi\Views\View;
// p21c home hero (docs/reference/hero_ref_v50.png). Served copies live in public/assets/hero/ (the originals stay on disk, not in the zip). A missing picture hides its slot; DEMO_UI shows a placeholder box.
$heroLive = \Pratyangi\Views\ShopInfo::aiTryOn();
$heroDir = dirname(__DIR__, 3) . '/public/assets/hero/';
$u = static fn (string $f): string => View::e(View::asset('/assets/hero/' . $f));
$heroImg = static function (string $file, string $alt, int $w, int $h, string $extra = '') use ($heroDir, $u): string {
    return is_file($heroDir . $file)
        ? '<img src="' . $u($file) . '" alt="' . View::e($alt) . '" width="' . $w . '" height="' . $h . '" loading="eager" decoding="async"' . $extra . '>'
        : (\Pratyangi\Views\ShopInfo::demoUi() ? '<span class="pf_heroPh" aria-hidden="true"></span>' : '');
};
$bg = is_file($heroDir . 'hero_bg_1600.webp')
    ? '<picture><source media="(max-width:767px)" srcset="' . $u('hero_bg_900.webp') . '" width="900" height="1166"><img src="' . $u('hero_bg_1600.webp') . '" srcset="' . $u('hero_bg_1600.webp') . ' 1600w, ' . $u('hero_bg_2880.webp') . ' 2880w" sizes="100vw" alt="Model in a red and gold silk saree" width="2880" height="1166" loading="eager" decoding="async" fetchpriority="high"></picture>'
    : '';
$logo = $heroImg('hero_yeedi_logo.webp', "YEEDI'S Product", 400, 102);
$phone = $heroImg('hero_tryon_phone.webp', '', 360, 574);
$arrow = $heroImg('hero_arrow.png', '', 454, 320, ' class="pf_heroArrow"');
?><section class="pf_hero" id="top" aria-label="Pratyangi Fashions">
<div class="pf_heroBg"><?= $bg ?></div>
<div class="pf_heroText">
<p class="pf_heroEyebrow"><span>WOVEN WITH HERITAGE</span></p>
<h1 class="pf_heroTitle">Timeless Sarees <em>for Every Occasion</em></h1>
<p class="pf_heroSub">Exquisite collection of pure silk sarees crafted to make every moment memorable.</p>
<div class="pf_heroBadge"><?php if ($logo !== '') { ?><span class="pf_heroLogo"><?= $logo ?></span><?php } ?><i>Quality You Can Trust</i></div>
</div>
<aside class="pf_heroTry" aria-label="Try it on">
<p class="pf_heroHead"><span class="pf_heroNew">New</span><span class="pf_heroSee">SEE IT. LOVE IT.</span></p>
<div class="pf_heroBody"><div><h2>TRY IT ON</h2><p><span class="pf_heroDk">See how this saree looks on you!</span><span class="pf_heroMb">See how the saree looks on you!</span></p><?= $arrow ?></div><?php if ($phone !== '') { ?><span class="pf_heroPhone"><?= $phone ?></span><?php } ?></div>
<a class="pf_btnSolid pf_heroBtn" <?= $heroLive ? 'href="/account/notifications"' : 'href="#try-soon" role="button" data-pf-trysoon' ?>><?= Icons::svg('camera', 16) ?>TRY NOW</a>
<small><img src="/assets/figma/icons/try-sparkles.svg" alt="" width="16" height="16">Powered by AI Technology</small>
</aside>
<?php $pfRet = \Pratyangi\Views\ShopInfo::returnWindowDays() > 0; /* p27: "Easy Returns" only while the returns policy (/refund-policy) accepts returns, else "Pan-India Shipping" */ ?>
<ul class="pf_heroTrust"><li><?= Icons::svg('truck', 30, 1.5) ?><span>Secure<br>Delivery</span></li><li><?= Icons::svg('shield-check', 30, 1.5) ?><span>Quality<br>Assured</span></li><li><?= Icons::svg($pfRet ? 'rotate-ccw' : 'package', 30, 1.5) ?><span><?= $pfRet ? 'Easy<br>Returns' : 'Pan-India<br>Shipping' ?></span></li></ul>
</section>
