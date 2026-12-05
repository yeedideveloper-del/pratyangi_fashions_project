<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;

// Figma "Have a Coupon Code?" (bag, checkout, review). Only rendered when COUPONS_ENABLED; coupon.js quotes it and keeps the code for the next step.
?><form class="pf_coupon" data-pf="coupon-form" novalidate><label for="pf-coupon"><?= Icons::svg('tag', 18, 1.8) ?>Have a Coupon Code?</label><div class="pf_couponRow"><input id="pf-coupon" type="text" maxlength="30" autocomplete="off" autocapitalize="characters" placeholder="Enter coupon code" data-pf="coupon-code"/><button type="submit" class="pf_couponApply">Apply</button></div><?php if (!empty($couponPicks)) { /* B2 (p9): live ERP offers, tap to apply; the ERP still decides */ ?><div class="pf_couponPicks"><?php foreach ($couponPicks as $pick) { ?><button type="button" class="pf_couponPick" data-pf-pick="<?= htmlspecialchars($pick, ENT_QUOTES) ?>"><?= htmlspecialchars($pick, ENT_QUOTES) ?></button><?php } ?></div><?php } ?><p class="pf_couponMsg" role="status" data-pf="coupon-msg"></p><span hidden data-pf-coupon-applied=""></span></form>
