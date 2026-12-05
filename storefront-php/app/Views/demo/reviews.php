<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;
use Pratyangi\Views\View;

/** @var list<array<string,mixed>> $reviews */
/** @var list<array<string,mixed>> $pending */
// Figma 12: Reviewed (n) / Pending Reviews (n) tabs and the review cards. Made-up reviews (DemoData::reviews()); Delete only shows a toast.
$live = $live ?? false; // SF32: real reviews (ReviewPages): edit by order item, real delete, an "awaiting approval" note
$stars = static fn (float $r): string => '<span class="pf_dStars" role="img" aria-label="' . $r . ' out of 5" style="--r:' . ($r * 20) . '%"></span>';
?><div class="pf_dTabs" role="tablist"><button type="button" role="tab" aria-selected="true" aria-controls="pf-rv-done" id="pf-tab-done">Reviewed (<?= count($reviews) ?>)</button><button type="button" role="tab" aria-selected="false" aria-controls="pf-rv-todo" id="pf-tab-todo" tabindex="-1">Pending Reviews (<?= count($pending) ?>)</button></div>
<div id="pf-rv-done" role="tabpanel" aria-labelledby="pf-tab-done"><?php foreach ($reviews as $r) { ?><article class="pf_dReview"><div class="pf_dRvImg"><img src="<?= View::e($r['image']) ?>" alt="" width="184" height="195" loading="lazy"/><?php if ($r['photos'] > 0) { ?><span><?= (int) $r['photos'] ?>+ Images</span><?php } ?></div>
<div class="pf_dRvBody"><header><div><h3><?= View::e($r['name']) ?></h3><p><?= View::e($r['variant']) ?></p></div><small>Reviewed on <?= View::e($r['date']) ?><?= ($r['status'] ?? 'approved') === 'pending' ? ' · Awaiting approval' : '' ?></small></header>
<p class="pf_dRating"><?= $stars((float) $r['rating']) ?><span><?= View::e((string) $r['rating']) ?></span></p><p class="pf_dRvText"><?= View::e($r['text']) ?></p>
<div class="pf_dRvActs"><a class="pf_dOutline pf_dGoldLine" href="/account/reviews/edit?<?= $live ? 'item=' . (int) $r['itemId'] : 'id=' . (int) $r['id'] ?>"><?= Icons::svg('pencil', 14, 2) ?>Edit Review</a><button type="button" class="pf_dOutline" data-demo-dialog="pf-del-<?= (int) $r['id'] ?>"><?= Icons::svg('trash-2', 14, 2) ?>Delete</button></div></div></article>
<dialog id="pf-del-<?= (int) $r['id'] ?>" class="pf_dDel" aria-labelledby="pf-del-h-<?= (int) $r['id'] ?>"><form method="dialog"><button class="pf_dClose pf_dRound pf_dDelX" value="no" aria-label="Close"><?= Icons::svg('x', 18, 2) ?></button><span class="pf_dDelIc"><?= Icons::svg('trash-2', 26, 1.6) ?></span><h2 id="pf-del-h-<?= (int) $r['id'] ?>" class="pf_dDisplay">Delete Review?</h2><p>Are you sure you want to delete this review?<br/>This action cannot be undone.</p>
<div class="pf_dDelItem"><img src="<?= View::e($r['image']) ?>" alt="" width="75" height="80"/><div><b><?= View::e($r['name']) ?></b><p><?= View::e($r['variant']) ?></p><p class="pf_dRating"><?= $stars((float) $r['rating']) ?><span><?= View::e((string) $r['rating']) ?></span></p></div></div>
<div class="pf_dDelActs"><button class="pf_dBtn pf_dGhost" value="no"><span>Cancel</span></button><button class="pf_dBtn" value="yes" <?= $live ? 'data-pf="review-delete" data-id="' . (int) $r['id'] . '"' : 'data-demo-toast="Preview only: nothing was deleted."' ?>><?= Icons::svg('trash-2', 16, 1.8) ?><span>Yes, Delete</span></button></div></form></dialog>
<?php } ?></div>
<div id="pf-rv-todo" role="tabpanel" aria-labelledby="pf-tab-todo" hidden><?php foreach ($pending as $r) { ?><article class="pf_dReview"><div class="pf_dRvImg"><img src="<?= View::e($r['image']) ?>" alt="" width="184" height="195" loading="lazy"/></div>
<div class="pf_dRvBody"><header><div><h3><?= View::e($r['name']) ?></h3><p><?= View::e($r['variant']) ?></p></div><small><?= View::e($r['date']) ?></small></header><p class="pf_dRvText">How did you like it? Tell other shoppers about the fabric, colour and fit.</p>
<div class="pf_dRvActs"><a class="pf_dOutline pf_dGoldLine" href="/account/reviews/edit?<?= $live ? 'item=' . (int) $r['itemId'] : 'id=' . (int) $r['id'] ?>"><?= Icons::svg('pencil', 14, 2) ?>Write Review</a></div></div></article><?php } ?></div>
