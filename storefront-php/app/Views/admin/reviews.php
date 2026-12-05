<?php
declare(strict_types=1);

use Pratyangi\Views\View;

/** @var string|null $name the signed-in admin (null = the key form) */
/** @var list<array{id:int,name:string,sku:string,stars:int,text:string,firstName:string,orderNo:string,date:string}> $rows */
// REV-1: the review moderation queue. Approve shows the review on the product page; Reject keeps it hidden (reason optional, staff only).
?><main class="pf_doc pf_admin"><article class="pf_docBody"><h1>Review moderation</h1>
<?php if ($name === null) { ?><form class="pf_adminLogin" data-pf-admin-login><p>Enter the admin key (the same key as the stock alerts) and your name. Your name is saved with each approval.</p><label for="pf-ak">Admin key</label><input id="pf-ak" class="pf_adminField" type="password" autocomplete="off" required data-pf-key/><label for="pf-an">Your name</label><input id="pf-an" class="pf_adminField" type="text" maxlength="40" autocomplete="name" required data-pf-name/><button type="submit" class="pf_btnSolid">Sign in</button><p class="pf_adminNote" role="status" data-pf-note></p></form>
<?php } else { ?><p class="pf_adminNote">Signed in as <?= View::e($name) ?>. <?= count($rows) ?> waiting.</p><p class="pf_adminNote" role="status" data-pf-note></p>
<?php if ($rows === []) { ?><p>No reviews are waiting.</p><?php } ?><ul class="pf_adminList"><?php foreach ($rows as $r) { ?><li class="pf_adminItem" data-pf-review="<?= $r['id'] ?>"><p class="pf_adminHead"><strong><?= View::e($r['name']) ?></strong> <span class="pf_adminStars" aria-label="<?= $r['stars'] ?> out of 5"><?= str_repeat('★', $r['stars']) . str_repeat('☆', 5 - $r['stars']) ?></span></p><p class="pf_adminMeta"><?= View::e($r['firstName']) ?> · Order <?= View::e($r['orderNo']) ?> · <?= View::e(substr($r['date'], 0, 16)) ?></p><p class="pf_adminText"><?= $r['text'] !== '' ? View::e($r['text']) : '<em>No text, stars only.</em>' ?></p><label for="pf-rr-<?= $r['id'] ?>">Reject reason (optional, staff only)</label><input id="pf-rr-<?= $r['id'] ?>" class="pf_adminField" type="text" maxlength="200" data-pf-reason/><div class="pf_adminBtns"><button type="button" class="pf_btnSolid" data-pf-act="approve">Approve</button><button type="button" class="pf_btnOutline" data-pf-act="reject">Reject</button></div></li><?php } ?></ul><?php } ?>
</article></main>
