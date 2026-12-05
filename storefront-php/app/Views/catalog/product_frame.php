<?php
declare(strict_types=1);

use Pratyangi\Web\HeaderAccount;

/** @var HeaderAccount|null $account the signed-in visitor for the header, or null */
/** @var string $inner already-escaped page content (the product, or a message box) */
$account = $account ?? null;
// ProductFrame of the web: header, a "Back to New Arrivals" link, the content, footer.
?><main class="udK_nG_page"><?php require dirname(__DIR__) . '/partials/header.php'; ?><div class="udK_nG_wrap"><?php $crumbs = $crumbs ?? [['New Arrivals', '/new-arrivals']]; /* SF5: Home > collection > product; the last one is the open page */ ?><nav class="udK_nG_back pf_bc" aria-label="Breadcrumb"><ol><li><a href="/">Home</a></li><?php foreach ($crumbs as $i => [$cLabel, $cHref]) { ?><li><?php if ($cHref !== null) { ?><a href="<?= \Pratyangi\Views\View::e($cHref) ?>"><?= \Pratyangi\Views\View::e($cLabel) ?></a><?php } else { ?><span aria-current="page"><?= \Pratyangi\Views\View::e($cLabel) ?></span><?php } ?></li><?php } ?></ol></nav><?= $inner ?></div><?php require dirname(__DIR__) . '/partials/footer.php'; ?></main>
