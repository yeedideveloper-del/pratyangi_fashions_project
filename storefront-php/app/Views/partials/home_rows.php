<?php
declare(strict_types=1);

use Pratyangi\Views\View;

// SF22: Wedding Collection, Festive Collections, Best Sellers - same row markup as New Arrivals; LandingController fills each with real products
// v53: no SKU repeats across rows; a row with < 2 cards is empty and hidden (no padding with the newest). Best Sellers = most pieces in paid orders.
/** @var array{wedding:list<array<string,mixed>>,festive:list<array<string,mixed>>,best:list<array<string,mixed>>} $rows */
/** @var bool $catalogError */
$homeRows = [['wedding', 'Wedding Collection'], ['festive', 'Festive Collections'], ['best', 'Best Sellers']];
foreach ($homeRows as [$rowId, $rowTitle]) {
    $products = $rows[$rowId] ?? [];
    if ($products === [] && !$catalogError) {
        continue;
    }
    ?><section class="YnyroG_arrivalsSection pf_homeRow" id="<?= View::e($rowId) ?>"><div class="YnyroG_collectionRow"><div class="YnyroG_sectionHeading"><h2><?= View::e($rowTitle) ?></h2><a href="/new-arrivals" class="YnyroG_seeAll">See all <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-chevron-right" aria-hidden="true"><path d="m9 18 6-6-6-6"></path></svg></a></div><?php require __DIR__ . '/products.php'; ?></div></section><?php
}
