<?php
declare(strict_types=1);

use Pratyangi\Orders\OrderCard;
use Pratyangi\Views\Icons;
use Pratyangi\Views\View;

/** @var list<array<string,mixed>> $orders OrderCard rows, newest first */
/** @var array<string,string> $photos OrderCard::photoMap (none = the neutral no-photo picture) */
// P2 (Figma order dashboard): order card = ID, placed | items | total, thumbnails (+N more), status chip with dot + date line, View Details + Buy Again / Track Order.
$photos = $photos ?? [];
?><ul class="pf_ordList pf_ordCards"><?php foreach ($orders as $o) {
    $no = rawurlencode($o['orderNo']);
    $items = $o['items'];
    $count = array_sum(array_map(static fn (array $i): int => (int) $i['quantity'], $items));
    $pics = [];
    foreach ($items as $i) {
        $pics[] = [OrderCard::photoSrc($photos, (string) ($i['sku'] ?? ''), 160, $i['image'] ?? null), (string) $i['name']];
    }
    $status = (string) $o['status'];
    $when = (string) ($o['events'][$status] ?? '');
    $whenLine = $when === '' ? '' : ($status === 'cancelled' ? 'Cancelled on ' . $when : 'on ' . $when);
    $track = in_array($status, ['shipped', 'out'], true) && str_starts_with((string) $o['trackUrl'], 'https://'); // only a real courier link, never javascript: from ERP data
    $again = in_array($status, ['delivered', 'cancelled', 'refunded', 'rto'], true) ? array_values(array_filter(array_map(static fn (array $i): string => (string) ($i['sku'] ?? ''), $items))) /* the bag line id, colour included */ : [];
    ?><li class="pf_ordCard"><div class="pf_ordCardMain"><p class="pf_ordId">Order ID #<?= View::e($o['orderNo']) ?></p><p class="pf_ordMeta">Placed on <?= View::e($o['placed']) ?><span aria-hidden="true">|</span><?= $count ?> item<?= $count === 1 ? '' : 's' ?><span aria-hidden="true">|</span><b><?= View::e($o['total']) ?></b></p><?php if (($o['cod'] ?? '') === 'due') { /* COD-1 */ ?><p class="pf_ordMeta">Cash on delivery – pay <?= View::e($o['total']) ?> at delivery</p><?php } ?><?php if (count($items) === 1) { ?><div class="pf_ordOne"><img class="pf_ordThumb" src="<?= View::e($pics[0][0]) ?>" alt="" width="64" height="80" loading="lazy" decoding="async"/><span><strong><?= View::e($items[0]['name']) ?></strong><small>Qty: <?= (int) $items[0]['quantity'] ?></small></span></div><?php } else { ?><div class="pf_ordThumbs"><?php $shown = 0; foreach ($pics as [$pic, $name]) { if ($shown === 3) { break; } $shown++; ?><img class="pf_ordThumb" src="<?= View::e($pic) ?>" alt="<?= View::e($name) ?>" width="64" height="80" loading="lazy" decoding="async"/><?php } ?><?php if (count($items) > $shown) { ?><span class="pf_ordMore"><b>+<?= count($items) - $shown ?></b><small><?= $shown === 0 ? 'Items' : 'More Items' ?></small></span><?php } ?></div><?php } ?></div><div class="pf_ordState"><span class="pf_chip pf_chip_<?= View::e($status) ?>"><i aria-hidden="true"></i><?= View::e($status === 'paid' && ($o['cod'] ?? '') === 'due' ? 'Placed' : OrderCard::label($status)) ?></span><?php if ($whenLine !== '') { ?><span class="pf_ordWhen"><?= View::e($whenLine) ?></span><?php } ?><?php $ret = $o['ret'] ?? null; /* EP4f: return state from the ERP (delivered orders only) */ if ($ret !== null && $ret[0] === 'open') { ?><span class="pf_ordWhen"><?= View::e($ret[1]) ?></span><?php } elseif ($ret !== null && $ret[0] === 'help') { $wa = \Pratyangi\Views\ShopInfo::whatsappLink(); ?><span class="pf_ordWhen"><a href="<?= View::e($wa !== '' ? $wa . '?text=' . rawurlencode('Help with order ' . $o['orderNo']) : '/account/help') ?>"<?= $wa !== '' ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>Need help? Contact us on WhatsApp</a></span><?php } ?></div><div class="pf_ordBtns"><a class="pf_btnOutline" href="/account/orders/<?= View::e($no) ?>">View Details<?= Icons::svg('chevron-right', 16, 2) ?></a><?php if (($o['ret'][0] ?? '') === 'request') { ?><a class="pf_btnOutline" href="/account/orders/<?= View::e($no) ?>/return">Request return</a><?php } ?><?php if ($track) { ?><a class="pf_btnSolid" href="<?= View::e($o['trackUrl']) ?>" target="_blank" rel="noopener noreferrer">Track Order</a><?php } elseif ($again !== []) { ?><button type="button" class="pf_btnSolid" data-pf-buy-again="<?= View::e(json_encode($again)) ?>">Buy Again</button><?php } ?></div></li><?php } ?></ul>
