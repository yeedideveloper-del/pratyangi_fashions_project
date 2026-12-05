<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;

/** @var int $active 1 = Delivery, 2 = Review & Place Order (P1: no Payment step, Razorpay sits inside Review) */
/** @var string $backHref where the Back button goes (bag from step 1, delivery from step 2) */
/** @var string $backLabel */
$active = $active ?? 1;
$stepDefs = [1 => ['Delivery', '/checkout'], 2 => ['Review &amp; Place Order', '']];
?><a class="BpPmcW_continue pf_stepBack" href="<?= $backHref ?>" data-pf-step-back-link><?= Icons::svg('arrow-left', 18, 2) ?><span><?= $backLabel ?></span></a><ol class="FVHMJa_steps pf_steps2" aria-label="Checkout progress"><?php foreach ($stepDefs as $n => [$label, $href]) { $now = $n === $active; ?><li<?= $now ? ' class="FVHMJa_stepActive" aria-current="step"' : ($n < $active ? ' class="FVHMJa_stepActive pf_stepDone"' : '') ?>><?php if ($n < $active) { /* a done step links back */ ?><a href="<?= $href ?>"><span class="FVHMJa_stepNumber"><?= $n ?></span><span class="FVHMJa_stepLabel"><?= $label ?></span></a><?php } else { ?><span class="FVHMJa_stepNumber"><?= $n ?></span><span class="FVHMJa_stepLabel"><?= $label ?></span><?php } ?></li><?php } ?></ol>
