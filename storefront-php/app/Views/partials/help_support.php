<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;
use Pratyangi\Views\ShopInfo;
use Pratyangi\Views\View;

/** @var bool $demoUi */
// UI8-G: Help & Support as in Figma (Get Help Quickly, Contact Our Support Team, FAQ). Phone, WhatsApp, email and hours come only from
// the SHOP_* settings (a card whose setting is empty is not shown). Live Chat and the COD / discount / membership questions are DEMO_UI only.
$demo = (bool) ($demoUi ?? false);
$pill = ' <span class="pf_dPill">Preview</span>';
$phone = ShopInfo::phone();
$hours = ShopInfo::hours();
$email = ShopInfo::email();
$wa = ShopInfo::whatsappLink();
$quick = [
    ['package', 'Track your Order', 'Check your order status and delivery updates', '/account/orders'],
    ['truck', 'Returns &amp; Exchanges', 'Learn about our return and exchange policy', '/refund-policy'],
    ['credit-card', 'Payments &amp; Refunds', 'Get help with payment and refunds', '/payment-policy'],
    ['tag', 'Products &amp; Sizing', 'Fabric details and product care', '/new-arrivals'],
    [$demo ? 'crown' : 'house', $demo ? 'Account &amp; Membership' : 'Your Account', $demo ? 'Manage your account and membership benefits' : 'Manage your profile and addresses', '/account?view=profile'],
];
$contact = [];
if ($demo) {
    $contact[] = ['info', 'Live Chat' . $pill, ['Get instant answers from our support team'], '', ' data-demo-toast="Preview only: live chat is not available yet."'];
}
if ($phone !== '') {
    $contact[] = ['headset', 'Call Us', array_filter([$phone, $hours]), 'tel:' . preg_replace('/[^0-9+]/', '', $phone), ''];
}
if ($email !== '') {
    $contact[] = ['mail-warning', 'Email Us', [$email], 'mailto:' . $email, ''];
}
if ($wa !== '') {
    $contact[] = ['wa', 'WhatsApp', array_filter([$phone, 'Chat with us on WhatsApp']), $wa, ' target="_blank" rel="noopener noreferrer"'];
}
$faq = [
    ['How can I track my order?', 'Open <a href="/account/orders">My Orders</a> and choose the order: it shows each step and, once shipped, the tracking.'],
    ['What is your return and exchanges policy?', 'Please read our <a href="/refund-policy">returns and refund policy</a>.'],
    ['How long does delivery take?', 'Please read our <a href="/shipping-policy">shipping policy</a> for dispatch and delivery times.'],
];
if ($demo) {
    $faq[] = ['Do you offer cash on delivery (COD)?' . $pill, 'Preview text: answer to be confirmed by the shop.'];
    $faq[] = ['How do I use a discount code?' . $pill, 'Preview text: answer to be confirmed by the shop.'];
}
$faq[] = ['Can I cancel or modify my order?', 'Open the order in <a href="/account/orders">My Orders</a>: while it has not been shipped you can ask to cancel it there.'];
$faq[] = ['Are your sarees authentic handlooms?', 'Yes. Our sarees are handwoven by master artisans.'];
if ($demo) {
    $faq[] = ['How does the membership program work?' . $pill, 'Preview text: membership is not live yet.'];
}
$grievance = ShopInfo::grievance()['email'];
?><div class="pf_help"><h2 class="pf_helpH">Get Help Quickly</h2><p class="pf_helpSub">Choose a topic to find the right support.</p>
<div class="pf_helpGrid pf_help3"><?php foreach ($quick as [$ic, $title, $line, $href]) { ?><a class="pf_helpCard" href="<?= $href ?>"><span class="pf_helpIc"><?= Icons::svg($ic, 20, 1.6) ?></span><?= Icons::svg('chevron-right', 18, 2, 'pf_helpGo') ?><b><?= $title ?></b><small><?= $line ?></small></a><?php } ?></div>
<?php if ($contact) { ?><h2 class="pf_helpH pf_helpRule">Contact Our Support Team</h2><p class="pf_helpSub">Still need help? Our team is always here for you.</p>
<div class="pf_helpGrid pf_help2"><?php foreach ($contact as [$ic, $title, $lines, $href, $attr]) { $tag = $href === '' ? 'button type="button"' : 'a href="' . View::e($href) . '"'; ?><<?= $tag . $attr ?> class="pf_helpCard"><span class="pf_helpIc"><?= $ic === 'wa' ? '<img src="/assets/images/figma/why-whatsapp.svg" alt="" width="20" height="20"/>' : Icons::svg($ic, 20, 1.6) ?></span><?= Icons::svg('chevron-right', 18, 2, 'pf_helpGo') ?><b><?= $title ?></b><?php foreach ($lines as $l) { ?><small><?= View::e($l) ?></small><?php } ?></<?= $href === '' ? 'button' : 'a' ?>><?php } ?></div><?php } ?>
<section class="pf_helpFaq" aria-labelledby="pf-faq-h"><h2 id="pf-faq-h" class="pf_helpH"><span class="pf_helpQ" aria-hidden="true">?</span>Frequently Asked Questions</h2><?php foreach ($faq as [$q, $a]) { ?><details name="pf-faq"><summary><?= $q ?><?= Icons::svg('chevron-down', 16, 2) ?></summary><p><?= $a ?></p></details><?php } ?></section>
<?php if ($grievance !== '') { ?><p class="pf_helpGriev">Grievance Officer: <a href="mailto:<?= View::e($grievance) ?>"><?= View::e($grievance) ?></a></p><?php } ?></div>
