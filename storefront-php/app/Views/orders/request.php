<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;
use Pratyangi\Views\ShopInfo;
use Pratyangi\Views\View;
use Pratyangi\Web\HeaderAccount;

/** @var HeaderAccount|null $account */
/** @var array<string,mixed> $o an OrderCard row */
/** @var string $action cancel | return */
/** @var bool $allowed cancel: not shipped yet; return: delivered and inside the return window */
/** @var list<string> $reasons */
/** @var string $reason the chosen reason ('' = not chosen yet) */
/** @var int $returnDays */
$account = $account ?? null;
// UI7b: cancel (before it ships) or return (after delivery) = choose a reason, then confirm. Nothing is changed on this site:
// shortcut: the confirmed request goes to the shop by WhatsApp / email (preview: nothing is sent) until the ERP takes cancellations and returns.
$cancel = $action === 'cancel';
$no = rawurlencode($o['orderNo']);
$base = '/account/orders/' . $no . '/' . $action;
$text = ($cancel ? 'Please cancel my order ' : 'I would like to return my order ') . $o['orderNo'] . '. Reason: ' . $reason;
$wa = ShopInfo::whatsappLink();
$mail = ShopInfo::email();
?><main class="pf_doc"><?php require dirname(__DIR__) . '/partials/header.php'; ?><article class="pf_docBody pf_ord"><a class="pf_ordBack" href="/account/orders/<?= View::e($no) ?>"><?= Icons::svg('arrow-left', 18, 2) ?><span>Order <?= View::e($o['orderNo']) ?></span></a><?php if ($o['demo']) { ?><p class="pf_docDraft" role="note"><strong>PREVIEW</strong> Made-up order (staging preview): nothing is sent.</p><?php } ?><h1><?= $cancel ? 'Cancel order' : 'Request a return' ?></h1><?php if (!$allowed) { ?><p class="pf_docLead"><?= $cancel ? 'Already shipped. Request a return after delivery.' : ($returnDays > 0 ? 'Returns can be requested within ' . $returnDays . ' days of delivery. This order is not eligible.' : 'This shop does not take returns.') ?></p><div class="pf_emptyActions pf_ordActions"><a class="pf_emptyBtn" href="/account/orders/<?= View::e($no) ?>">Back to order</a></div><?php } elseif ($reason === '') { ?><p class="pf_docLead"><?= $cancel ? 'Why cancel? Full refund to how you paid.' : 'Tell us what went wrong. Returns are accepted within ' . $returnDays . ' days of delivery; we arrange the pickup.' ?></p><form class="pf_ordForm" method="get" action="<?= View::e($base) ?>"><fieldset><legend>Reason</legend><?php foreach ($reasons as $i => $r) { ?><label><input type="radio" name="reason" value="<?= View::e($r) ?>" required/><span><?= View::e($r) ?></span></label><?php } ?></fieldset><div class="pf_emptyActions pf_ordActions"><button type="submit" class="pf_emptyBtn"><?= $cancel ? 'Continue to cancel' : 'Continue' ?></button><a class="pf_emptyBtn pf_emptyGhost" href="/account/orders/<?= View::e($no) ?>">Keep my order</a></div></form><?php } elseif ($o['demo']) { ?><section class="pf_ordPlaced" role="status"><?= Icons::svg('package', 36, 1.5) ?><h2><?= $cancel ? 'Cancellation requested' : 'Return requested' ?></h2><p>Reason: <?= View::e($reason) ?>. Preview only: nothing was sent.</p></section><div class="pf_emptyActions pf_ordActions"><a class="pf_emptyBtn" href="/account/orders/<?= View::e($no) ?>">Back to order</a></div><?php } else { ?><p class="pf_docLead">Reason: <?= View::e($reason) ?>. Send this request to the shop; we confirm it within one working day<?= $cancel ? ' and refund the full amount to how you paid' : ' and arrange the pickup' ?>.</p><div class="pf_emptyActions pf_ordActions"><?php if ($wa !== '') { ?><a class="pf_emptyBtn" href="<?= View::e($wa . '?text=' . rawurlencode($text)) ?>" target="_blank" rel="noopener noreferrer">Send on WhatsApp</a><?php } ?><?php if ($mail !== '') { ?><a class="pf_emptyBtn<?= $wa !== '' ? ' pf_emptyGhost' : '' ?>" href="<?= View::e('mailto:' . $mail . '?subject=' . rawurlencode(($cancel ? 'Cancel order ' : 'Return order ') . $o['orderNo']) . '&body=' . rawurlencode($text)) ?>">Send by email</a><?php } ?><a class="pf_emptyBtn pf_emptyGhost" href="<?= View::e($base) ?>">Change reason</a></div><?php } ?></article><?php require dirname(__DIR__) . '/partials/footer.php'; ?></main>
