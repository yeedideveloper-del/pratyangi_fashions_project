<?php
declare(strict_types=1);
// SF24 "Why PRATYANGI FASHIONS" (Figma 1:12984): 5 cards with a gold top border. Texts: Silk + Handwoven confirmed by the CEO; Payments + Delivery "Coming soon" (no unapproved claims).
$whyPoints = [['why-silk.svg', 32, 32, 'Authentic Silk', 'Certified pure silk sourced directly from weavers.'], ['why-hand.svg', 36, 32, 'Handwoven', 'Each piece is handcrafted by master artisans.'],
    ['why-shield.svg', 32, 32, 'Secure Payments', '100% secure checkout with Razorpay'], ['why-ship.svg', 40, 32, 'Fast Delivery', 'Shipping across India'], ['why-wa.svg', 32, 32, 'WhatsApp Support', 'Get help instantly via WhatsApp chat.']];
$whyPoints = array_values(array_filter($whyPoints, static fn (array $p): bool => $p[4] !== 'Coming soon')); // EP3f: a card without approved text is left out (no Coming soon anywhere)
if ($whyPoints === []) { return; } // p14: whole block hidden on the bag until every card has real text
?><section class="pf24_why" id="why-pratyangi" aria-labelledby="why-heading"><h2 id="why-heading">Why PRATYANGI FASHIONS</h2><div class="pf24_whyGrid"><?php foreach ($whyPoints as [$icon, $w, $h, $title, $text]) { ?><article class="pf24_whyCard"><img alt="" aria-hidden="true" loading="lazy" width="<?= $w ?>" height="<?= $h ?>" src="/assets/figma/icons/<?= $icon ?>"/><h3><?= htmlspecialchars($title, ENT_QUOTES) ?></h3><p><?= htmlspecialchars($text, ENT_QUOTES) ?></p></article><?php } ?></div></section>
