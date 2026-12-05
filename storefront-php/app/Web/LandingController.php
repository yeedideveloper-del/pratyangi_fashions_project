<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Catalog\CatalogService;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;
use Pratyangi\Views\View;

/** GET / (the landing page) and GET /soon. */
final class LandingController
{
    /** The web's home page shows the first four products, in-stock ones first. */
    private const SHOWN = 8; // SF22: New Arrivals shows up to 8

    /**
     * @param (\Closure(string):(array<string,mixed>|null))|null $sessionLookup cookie token => customer row or null (the app passes
     *        AuthService::customerForToken; tests pass a fake). It is only called when a pf_session cookie is present.
     */
    public function __construct(private CatalogService $catalog, private ?\Closure $sessionLookup = null, private ?Logger $logger = null, private ?\Closure $soldCounts = null)
    {
    }

    /** The signed-in header state, or null (signed out). Never throws: the landing page must render whatever happens to the lookup. */
    private function account(?string $token): ?HeaderAccount
    {
        if ($token === null || $token === '' || $this->sessionLookup === null) {
            return null;
        }
        try {
            $row = ($this->sessionLookup)($token);
            return is_array($row) ? HeaderAccount::fromRow($row) : null;
        } catch (\Throwable $e) {
            $this->logger?->warn('landing: session lookup failed', ['exception' => get_class($e)]); // class only, never the cookie
            return null;
        }
    }

    /**
     * v53 / v54b: New Arrivals + the home rows in page order. Each row takes from its own pool (pins / occasion / sales rank / offers) the sarees
     * not shown yet first, then fills up to 4 with ones already shown, least-used first (a small catalogue still fills every row). Shop Our Sarees
     * tiles never count as shown. Pins and Best Sellers keep their order; other rows are in-stock first, then crc32(IST day + SKU): same all day
     * for everyone (cache-safe), new each day. A row is hidden only when its own pool has fewer than 2 sarees.
     * @param list<array<string,mixed>> $all @param array<string,int> $counts sku => pieces sold
     * @return array{0:list<array<string,mixed>>,1:array{wedding:list<array<string,mixed>>,festive:list<array<string,mixed>>,best:list<array<string,mixed>>,offers:list<array<string,mixed>>}}
     */
    public static function rows(array $all, array $counts, string $day): array
    {
        $used = []; // sku => rows it is in so far
        $take = static function (array $list, int $n, int $min) use (&$used): array {
            if (count($list) < $min) {
                return [];
            }
            $fresh = array_values(array_filter($list, static fn (array $p): bool => !isset($used[$p['sku']])));
            $again = array_values(array_filter($list, static fn (array $p): bool => isset($used[$p['sku']])));
            usort($again, static fn (array $a, array $b): int => $used[$a['sku']] <=> $used[$b['sku']]); // least-used first; stable keeps the row's order
            $out = array_slice(array_merge($fresh, $again), 0, $n);
            foreach ($out as $p) {
                $used[$p['sku']] = ($used[$p['sku']] ?? 0) + 1;
            }
            return $out;
        };
        $daily = static function (array $l) use ($day): array {
            usort($l, static fn (array $a, array $b): int => [(int) $b['inStock'], crc32($day . $a['sku'])] <=> [(int) $a['inStock'], crc32($day . $b['sku'])]);
            return $l;
        };
        $where = static fn (callable $f): array => array_values(array_filter($all, $f));
        // STORE16: the shop's pinned new arrivals in pin order (up to 12); with no pins, the first 8, in-stock first
        $pinned = $where(static fn (array $p): bool => ($p['newArrival'] ?? null) !== null);
        usort($pinned, static fn (array $a, array $b): int => $a['newArrival'] <=> $b['newArrival']);
        usort($all, static fn (array $a, array $b): int => (int) $b['inStock'] <=> (int) $a['inStock']); // stable in PHP 8
        $products = $pinned !== [] ? $take($pinned, 12, 0) : $take($all, self::SHOWN, 0);
        $occasion = static fn (string $word): array => $daily($where(static fn (array $p): bool => stripos((string) ($p['occasion'] ?? ''), $word) !== false));
        $sold = $where(static fn (array $p): bool => ($counts[$p['sku']] ?? 0) > 0);
        usort($sold, static fn (array $a, array $b): int => $counts[$b['sku']] <=> $counts[$a['sku']]);
        $rows = ['wedding' => $take($occasion('Wedding'), 4, 2), 'festive' => $take($occasion('Festive'), 4, 2), 'best' => $take($sold, 4, 2)]; // Figma: 4 cards per row
        // real ERP offer prices only (MRP above the selling price); none = the "Join to get our first offers" card
        $rows['offers'] = $take($daily($where(static fn (array $p): bool => (bool) $p['inStock'] && (float) $p['mrp'] > (float) $p['price'])), 4, 2);
        return [$products, $rows];
    }

    /** @param string|null $sessionToken the pf_session cookie value, if any */
    public function home(?string $sessionToken = null): Response
    {
        $account = $this->account($sessionToken);
        $products = [];
        $error = false;
        $rows = ['wedding' => [], 'festive' => [], 'best' => [], 'offers' => []];
        try {
            $page = $this->catalog->list(['category' => null, 'q' => null, 'limit' => 100, 'cursor' => null]);
            [$products, $rows] = self::rows($page['page']['products'], $this->soldCounts !== null ? ($this->soldCounts)() : [], gmdate('Y-m-d', time() + 19800));
        } catch (\Throwable) {
            $error = true; // never shown to the visitor
        }
        $response = self::page('Pratyangi Fashions | Tradition Meets Elegance', View::render('home', ['products' => $products, 'rows' => $rows, 'catalogError' => $error, 'account' => $account, 'banners' => $this->catalog->banners(), 'sarees' => $this->catalog->shopSarees(), 'sections' => $error ? [] : $this->catalog->homeSections(), 'coupons' => $this->catalog->coupons()]), \Pratyangi\Views\ShopInfo::demoUi() ? ['site.js', 'bag.js', 'demo.js'] : ['site.js', 'bag.js'], // bag.js: the cards' "Add to cart"
            self::heroPreload()); // FIX2: the hero stage is the LCP picture: fetched before the CSS is parsed
        if ($sessionToken !== null && $sessionToken !== '') {
            $response->setHeader('Cache-Control', 'private, no-cache')->appendHeader('Vary', 'Cookie'); // the header differs per visitor; no-cache (not no-store) keeps Back instant (NAV1: no secrets on this page)
        }
        return $response;
    }

    /** p21c: the hero picture is the LCP: phones preload the 900 crop, others the 1600/2880 pair (same URLs as hero.php) */
    private static function heroPreload(): string
    {
        if (!is_file(dirname(__DIR__, 2) . '/public/assets/hero/hero_bg_1600.webp')) {
            return '';
        }
        $u = static fn (string $f): string => View::e(View::asset('/assets/hero/' . $f));
        return '<link rel="preload" as="image" href="' . $u('hero_bg_900.webp') . '" media="(max-width:767px)" fetchpriority="high"/>' // p27b: phones preload only their 900 crop, the rest only the 1600/2880 pair
            . '<link rel="preload" as="image" href="' . $u('hero_bg_1600.webp') . '" imagesrcset="' . $u('hero_bg_1600.webp') . ' 1600w, ' . $u('hero_bg_2880.webp') . ' 2880w" imagesizes="100vw" media="(min-width:768px)" fetchpriority="high"/>';
    }

    public function soon(): Response
    {
        return self::page('Not available yet | Pratyangi Fashions', View::render('soon'));
    }

    /** @param list<string> $scripts file names under /assets */
    private static function page(string $title, string $content, array $scripts = ['site.js'], string $meta = ''): Response
    {
        return Response::html(View::render('layout', ['title' => $title, 'content' => $content, 'scripts' => $scripts, 'meta' => $meta]));
    }
}
