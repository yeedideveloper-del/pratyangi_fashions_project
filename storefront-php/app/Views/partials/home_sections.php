<?php
declare(strict_types=1);

use Pratyangi\Views\View;

// v54f: custom home sections from the ERP (Home sections page). Same row + card markup as the other home rows; none = nothing printed.
/** @var list<array{title:string,subtitle:string,products:list<array<string,mixed>>,more:bool}> $sections */
$catalogError = false;
foreach ($sections ?? [] as $n => $section) {
    $products = $section['products'];
    ?><section class="YnyroG_arrivalsSection pf_homeRow pf_homeSection" id="home-section-<?= (int) $n + 1 ?>"><div class="YnyroG_collectionRow"><div class="YnyroG_sectionHeading"><div><h2><?= View::e($section['title']) ?></h2><?php if ($section['subtitle'] !== '') { ?><p class="pf_homeSub"><?= View::e($section['subtitle']) ?></p><?php } ?></div><?php if ($section['more']) { ?><a href="/new-arrivals" class="YnyroG_seeAll">View all <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-chevron-right" aria-hidden="true"><path d="m9 18 6-6-6-6"></path></svg></a><?php } ?></div><?php require __DIR__ . '/products.php'; ?></div></section><?php
}
