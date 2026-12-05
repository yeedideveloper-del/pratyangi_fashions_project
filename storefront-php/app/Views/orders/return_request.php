<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;
use Pratyangi\Views\ShopInfo;
use Pratyangi\Views\View;
use Pratyangi\Web\HeaderAccount;

/** @var HeaderAccount|null $account */
/** @var array<string,mixed> $o an OrderCard row */
/** @var array<string,mixed>|null $st the ERP return status (null = could not be read) */
/** @var array{0:string,1:string} $state request | open | help (ReturnService::state) */
$account = $account ?? null;
// EP4f: the real return request (ERP checks the 7-day window, the lines and the phone). Same building blocks as the UI7b request page.
$no = rawurlencode($o['orderNo']);
$wa = ShopInfo::whatsappLink();
$open = null;
foreach ($st['returns'] ?? [] as $r) {
    $open = in_array($r['status'] ?? '', ['REQUESTED', 'APPROVED', 'RECEIVED'], true) ? $r : $open;
}
$waHref = static fn (string $text): string => $wa !== '' ? $wa . '?text=' . rawurlencode($text) : '/account/help';
$steps = static function (string $returnNo) use ($waHref): string {
    return '<ol><li>Send 1 to 4 photos of the item and your order number on <a href="' . View::e($waHref('Return ' . $returnNo . ': photos')) . '" target="_blank" rel="noopener noreferrer">WhatsApp</a>.</li>'
        . '<li>Wait for our approval (we reply within one working day).</li>'
        . '<li>After approval, ship the item back to us yourself.</li>'
        . '<li>We refund your courier charge up to ₹100 against the courier receipt (send it on WhatsApp).</li></ol>';
};
?><main class="pf_doc"><?php require dirname(__DIR__) . '/partials/header.php'; ?><article class="pf_docBody pf_ord"><a class="pf_ordBack" href="/account/orders/<?= View::e($no) ?>"><?= Icons::svg('arrow-left', 18, 2) ?><span>Order <?= View::e($o['orderNo']) ?></span></a><h1>Request a return</h1><?php
if ($state[0] === 'request') { ?><p class="pf_docLead">Returns are for damaged, defective or wrong items, within 7 days of delivery. We offer an exchange first; a refund only when the exchange is not in stock.</p><form class="pf_ordForm" novalidate data-pf="return-form" data-order="<?= View::e($o['orderNo']) ?>"><fieldset><legend>Item(s) to return</legend><?php foreach ($st['items'] ?? [] as $it) { ?><label><input type="checkbox" name="item" value="<?= (int) $it['id'] ?>"<?= !empty($it['in_return']) ? ' disabled' : '' ?>/><span><?= View::e((string) $it['name']) ?><?= !empty($it['in_return']) ? ' (return already open)' : '' ?></span></label><?php } ?></fieldset><fieldset><legend>Reason</legend><?php foreach (['DAMAGED' => 'Damaged', 'DEFECTIVE' => 'Defective', 'WRONG_ITEM' => 'Wrong item received'] as $v => $l) { ?><label><input type="radio" name="reason" value="<?= $v ?>" required/><span><?= $l ?></span></label><?php } ?></fieldset><fieldset><legend>Note (optional)</legend><div class="pf_acct_form"><textarea name="note" aria-label="Note (optional)" rows="3" maxlength="500" placeholder="What is wrong with the item?"></textarea></div></fieldset><fieldset><label><input type="checkbox" name="photos" value="1" required/><span>I will send 1–4 photos + order no. on WhatsApp</span></label></fieldset><p class="pf_acct_result" role="status" data-pf="return-result" hidden></p><div class="pf_emptyActions pf_ordActions"><button type="submit" class="pf_emptyBtn">Send return request</button><a class="pf_emptyBtn pf_emptyGhost" href="/account/orders/<?= View::e($no) ?>">Keep my order</a></div></form><?php
} elseif ($state[0] === 'open' && $open !== null) { ?><section class="pf_ordPlaced" role="status"><?= Icons::svg('package', 36, 1.5) ?><h2><?= View::e(\Pratyangi\Orders\ReturnService::STATUS_LABELS[$open['status']] ?? 'Return requested') ?></h2><p>Return no. <?= View::e((string) $open['return_no']) ?></p></section><h2>Next steps</h2><?= $steps((string) $open['return_no']) ?><div class="pf_emptyActions pf_ordActions"><a class="pf_emptyBtn" href="/account/orders">Back to my orders</a></div><?php
} else { ?><p class="pf_docLead">This order cannot be returned online. Need help?</p><div class="pf_emptyActions pf_ordActions"><a class="pf_emptyBtn" href="<?= View::e($waHref('Help with order ' . $o['orderNo'])) ?>"<?= $wa !== '' ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>Contact us on WhatsApp</a><a class="pf_emptyBtn pf_emptyGhost" href="/account/orders/<?= View::e($no) ?>">Back to order</a></div><?php
} ?></article><?php require dirname(__DIR__) . '/partials/footer.php'; ?></main>
