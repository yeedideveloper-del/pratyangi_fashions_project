<?php
declare(strict_types=1);

use Pratyangi\Views\Icons;
use Pratyangi\Views\ShopInfo;

/** @var string $navActive the key of the open page: overview | orders | wishlist | addresses | payments | membership | reviews | notifications | help */
// The account sidebar of the pages that sit beside it (the wishlist). Same classes as /account.
$navRows = ShopInfo::accountNav(); // SF37: the one shared list
?><aside class="pnvDaq_sidebar"><nav aria-label="Account sections"><?php foreach ($navRows as [$navIcon, $navLabel, $navHref, $navKey, , $navSoon]) { $on = $navKey === $navActive; ?><a class="pnvDaq_navItem<?= $on ? ' pnvDaq_navActive' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= $navHref ?>"><?= Icons::svg($navIcon, 24, 1.5) ?><span><?= $navLabel ?></span><?= Icons::svg('chevron-right', 15) ?></a><?php } ?></nav><button type="button" class="pnvDaq_logout" data-pf="logout"><?= Icons::svg('log-out', 16) ?>Logout</button></aside>