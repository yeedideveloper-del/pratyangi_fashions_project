<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Catalog\CatalogService;
use Pratyangi\Catalog\Collation;
use Pratyangi\Catalog\ProductImage;
use Pratyangi\Catalog\Variants;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;
use Pratyangi\Support\Text;
use Pratyangi\Views\CatalogHtml;
use Pratyangi\Views\View;

/**
 * GET /new-arrivals (the listing, the target of every Shop menu and search link) and GET /product?sku=...
 * Both are drawn from the same catalogue service as the home page, with the markup and wording of the web's
 * NewArrivalsView and ProductView. The web loads the whole catalogue in the browser and filters it there; here the page is
 * rendered with the whole catalogue on it (the first page of the filtered set visible) and public/assets/listing.js does the filtering.
 * Nothing from the address is printed unescaped; an unknown ?fabric= value is ignored, as in the web.
 */
final class CatalogPages
{
    private const COOKIE = 'pf_session';
    /** The web's page size (9), price step (500) and "low stock" level (3). */
    public const PAGE_SIZE = 9;
    public const PRICE_STEP = 500;
    public const LOW_STOCK_AT = 3; // SF5: "Only N left" when N <= 3 (product.js uses 3 too)
    /** The web gives up on a catalogue of more than 2000 products ("too large to load in one go"). */
    private const MAX_PRODUCTS = 2000;
    private const STYLES = ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css'];
    /** Quick price ranges under the slider; null = no limit on that side. */
    private const PRESETS = [[null, 10000], [10000, 25000], [25000, 50000], [50000, 100000], [100000, null]];

    /**
     * @param (\Closure(string):(array<string,mixed>|null))|null $sessionLookup cookie token => customer row or null; only called when a pf_session cookie is sent
     */
    /** $catalogConnected false = ERP_MODE off: the shop has no catalogue yet (a setting, not an outage), so listings say "coming soon" with 200. */
    /** SF32 (REVIEWS_ENABLED): fn(string $sku): ReviewRepo::approved(); null = the product page shows no reviews */
    public ?\Closure $approvedReviews = null;

    /** REV-1 (REVIEWS_ENABLED): fn(): ReviewRepo::summaryBySku() for the card stars; null = no stars anywhere */
    public static ?\Closure $ratingsSource = null;
    private static ?array $ratingsMemo = null;

    public static function useRatings(?\Closure $source): void
    {
        self::$ratingsSource = $source;
        self::$ratingsMemo = null;
    }

    /** REV-1: sku => [average, count] of approved reviews (one query per request); any failure = no stars. @return array<string,array{0:float,1:int}> */
    public static function ratings(): array
    {
        if (self::$ratingsSource === null) {
            return [];
        }
        try {
            return self::$ratingsMemo ??= (self::$ratingsSource)();
        } catch (\Throwable) {
            return self::$ratingsMemo = [];
        }
    }

    public function __construct(private CatalogService $catalog, private ?\Closure $sessionLookup = null, private ?Logger $logger = null, private bool $catalogConnected = true)
    {
    }

    /** @return array{count:int,average:float,list:list<array{stars:int,text:string,date:string}>}|null a failure = no reviews shown, never a broken page */
    private function reviewsFor(string $sku): ?array
    {
        try {
            return $this->approvedReviews === null ? null : ($this->approvedReviews)($sku);
        } catch (\Throwable $e) {
            $this->logger?->warn('catalog pages: reviews lookup failed', ['exception' => get_class($e)]);
            return null;
        }
    }

    /** FIX2: /new-arrivals, /collection/* and /search while ERP_MODE is off: one centred empty state, 200. */
    private function comingSoon(Request $request): Response
    {
        $note = View::render('partials/empty_state', ['icon' => 'shopping-bag', 'title' => 'New collection on the way', 'line' => 'Our new sarees are being added. Please check back soon.', 'actions' => [['Go to home', '/']]]);
        $body = View::render('catalog/listing_message', ['account' => $this->account($request->cookie(self::COOKIE)), 'note' => $note]);
        return $this->page($request, 'New Arrivals | Pratyangi Fashions', self::LISTING_DESCRIPTION, $body, ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css'], ['site.js']);
    }

    /** $collection = a category slug (/collection/<slug>): the same listing with only that category's products; 404 when the catalogue has none. */
    public function newArrivals(Request $request, ?string $collection = null): Response
    {
        if (!$this->catalogConnected) {
            return $this->comingSoon($request);
        }
        $account = $this->account($request->cookie(self::COOKIE));
        $products = $this->products();
        $title = 'New Arrivals | Pratyangi Fashions';
        if ($collection !== null && CatalogLinks::hidden($collection)) { // p15: hidden in the ERP = not found
            $body = View::render('catalog/product_frame', ['account' => $account, 'inner' => CatalogHtml::note(CatalogHtml::NOT_FOUND)]);
            return $this->page($request, self::PRODUCT_TITLE, self::PRODUCT_DESCRIPTION, $body, self::STYLES, ['site.js'], 404);
        }
        if ($collection !== null && $products !== null) {
            $products = array_values(array_filter($products, static fn (array $p): bool => CatalogLinks::slug((string) ($p['category'] ?? '')) === $collection));
            if ($products === []) {
                foreach (array_merge(...array_values(CatalogLinks::WEB_MENU)) as $name) { // SF8: a menu collection with no products yet
                    if (CatalogLinks::slug($name) === $collection) {
                        $note = View::render('partials/empty_state', ['icon' => 'shopping-bag', 'title' => $name, 'line' => 'New pieces are on their way. Please check back soon.', 'actions' => [['Back to shop', '/new-arrivals']]]);
                        $body = View::render('catalog/listing_message', ['account' => $account, 'note' => $note]);
                        return $this->page($request, $name . ' | Pratyangi Fashions', self::collectionDescription($name), $body, ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css'], ['site.js']);
                    }
                }
                $body = View::render('catalog/product_frame', ['account' => $account, 'inner' => CatalogHtml::note(CatalogHtml::NOT_FOUND)]);
                return $this->page($request, self::PRODUCT_TITLE, self::PRODUCT_DESCRIPTION, $body, self::STYLES, ['site.js'], 404);
            }
            $title = $products[0]['category'] . ' | Pratyangi Fashions';
        }
        $occ = is_string($request->query['occasion'] ?? null) ? trim($request->query['occasion']) : ''; // p25: ?occasion= (Shop Our Sarees tiles); no match = the normal empty state
        if ($occ !== '' && $products !== null) {
            $products = array_values(array_filter($products, static fn (array $p): bool => stripos((string) ($p['occasion'] ?? ''), $occ) !== false));
        }
        if ($products === null || $products === []) {
            $note = $products === null ? CatalogHtml::note(CatalogHtml::UNAVAILABLE, true, true) : CatalogHtml::note(CatalogHtml::EMPTY);
            $body = View::render('catalog/listing_message', ['account' => $account, 'note' => $note]);
            return $this->page($request, 'New Arrivals | Pratyangi Fashions', self::LISTING_DESCRIPTION, $body, ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css'], ['site.js'], $products === null ? 503 : 200, $products === null);
        }

        $prices = array_map(static fn (array $p): float => View::incl($p) ?? 0.0, $products); // FIX2: the filter works on the shown (incl. GST) price
        $priceMin = (int) (floor(min($prices) / 1000) * 1000);
        $priceMax = max((int) (ceil(max($prices) / 5000) * 5000), $priceMin + self::PRICE_STEP);
        $category = static fn (array $p): string => (string) ($p['category'] ?? 'Other');
        $fabricNames = self::distinct(array_map(static fn (array $p): string => (string) ($p['fabric'] ?? ''), $products));
        $count = static function (string $key, string $value) use ($products, $category): int {
            $n = 0;
            foreach ($products as $p) {
                $mine = $key === 'category' ? $category($p) : (string) ($p[$key] ?? '');
                if ($mine === $value) {
                    $n++;
                }
            }
            return $n;
        };

        // ?fabric=... (repeatable) ticks fabrics this catalogue has; ?occasion=... filters the catalogue above (p25)
        $selected = array_values(array_filter(self::all($request, 'fabric'), static fn (string $name): bool => in_array($name, $fabricNames, true)));
        $matches = array_values(array_filter($products, static fn (array $p): bool => $selected === [] || in_array((string) ($p['fabric'] ?? ''), $selected, true)));
        $shown = [];
        foreach (array_slice($matches, 0, self::PAGE_SIZE) as $p) {
            $shown[$p['sku']] = true;
        }
        $showAllFabrics = false;
        foreach ($selected as $name) {
            if (array_search($name, $fabricNames, true) >= 5) {
                $showAllFabrics = true;
            }
        }

        $body = View::render('catalog/listing', [
            'account' => $account,
            'products' => $products,
            'heading' => $collection !== null ? (string) $products[0]['category'] : 'New Arrivals',
            'shown' => $shown,
            'categoryNames' => self::distinct(array_map($category, $products)),
            'fabricNames' => $fabricNames,
            'colorNames' => self::distinct(array_merge(...array_map([\Pratyangi\Catalog\Colours::class, 'names'], $products))), // SF21: the real ERP colours
            'colorCounts' => array_count_values(array_merge(...array_map([\Pratyangi\Catalog\Colours::class, 'names'], $products))),
            'colorHex' => array_column(array_merge(...array_map(static fn (array $p): array => array_filter($p['colours'] ?? [], static fn (array $c): bool => $c['hex'] !== null), $products)), 'hex', 'name'),
            'count' => $count,
            'inStockCount' => count(array_filter($products, static fn (array $p): bool => (bool) $p['inStock'])),
            'selectedFabrics' => $selected,
            'showAllFabrics' => $showAllFabrics,
            'matchCount' => count($matches),
            'totalPages' => max(1, (int) ceil(count($matches) / self::PAGE_SIZE)),
            'pageSize' => self::PAGE_SIZE,
            'priceMin' => $priceMin,
            'priceMax' => $priceMax,
            'priceStep' => self::PRICE_STEP,
            // SF21: only the quick ranges that hold at least one product (shown price)
            'presets' => array_values(array_filter(self::PRESETS, static fn (array $r): bool => array_filter($prices, static fn (float $x): bool => $x >= ($r[0] ?? 0) && ($r[1] === null || $x <= $r[1])) !== [])),
        ]);
        return $this->page($request, $title, str_starts_with($title, 'New Arrivals') ? self::LISTING_DESCRIPTION : self::collectionDescription(substr($title, 0, (int) strpos($title, ' | '))), $body,
            ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css', '0xslsry9_slir.css'], ['site.js', 'bag.js', 'listing.js']);
    }

    /** GET /search?q=: the matches of the header search (the same catalogue and cache as /api/v1/catalog/products?q=), up to 48. */
    public function search(Request $request): Response
    {
        if (!$this->catalogConnected) {
            return $this->comingSoon($request)->setHeader('X-Robots-Tag', 'noindex');
        }
        $q = $request->query['q'] ?? '';
        $q = is_string($q) ? Text::trim($q) : '';
        $q = Text::length($q) > 80 ? '' : $q;
        $products = [];
        $hint = '';
        $error = false;
        if (Text::length($q) < 2) {
            $hint = 'Type at least 2 characters to search.';
        } else {
            try {
                $products = $this->catalog->list(['category' => null, 'q' => $q, 'limit' => 48, 'cursor' => null])['page']['products'];
            } catch (\Throwable $e) {
                $this->logger?->warn('search page: catalogue unavailable', ['exception' => get_class($e)]);
                $error = true;
            }
            $hint = $products === [] && !$error ? 'No products found' : '';
        }
        $body = View::render('catalog/search', ['account' => $this->account($request->cookie(self::COOKIE)), 'q' => $q, 'products' => $products, 'catalogError' => $error, 'hint' => $hint]);
        return $this->page($request, 'Search | Pratyangi Fashions', 'Search the Pratyangi Fashions catalogue by name, colour or collection.', $body, ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css', '0xslsry9_slir.css'], ['site.js', 'bag.js'], 200, $error)->setHeader('X-Robots-Tag', 'noindex');
    }

    /** GET /wishlist: the frame; wishlist.js draws the saved items (the list is in the browser, so nothing here is per visitor). */
    public function wishlist(Request $request): Response
    {
        // UI10: the sized products' sizes (Variants, the one source) so "Move to bag" can open the size picker; the catalogue JSON stays as the contract says
        $sizes = [];
        foreach ($this->products() ?? [] as $p) {
            if (($attr = Variants::attr($p)) !== '') {
                $sizes[(string) $p['sku']] = $attr;
            }
        }
        $body = View::render('catalog/wishlist', ['account' => $this->account($request->cookie(self::COOKIE)), 'sizes' => $sizes]);
        return $this->page($request, 'Wishlist | Pratyangi Fashions', 'The pieces you saved at Pratyangi Fashions, ready to move to your bag.', $body, ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css', '0xslsry9_slir.css'], ['site.js', 'bag.js', 'wishlist.js'])->setHeader('X-Robots-Tag', 'noindex');
    }

    public function product(Request $request): Response
    {
        $account = $this->account($request->cookie(self::COOKIE));
        $sku = self::all($request, 'sku')[0] ?? '';
        $products = $sku === '' ? [] : $this->products();
        $found = null;
        if ($products !== null) {
            foreach ($products as $p) {
                if ((string) $p['sku'] === $sku) {
                    $found = $p;
                    break;
                }
            }
        }
        if ($found === null) {
            // no sku, a sku the catalogue does not have (404), or a catalogue that cannot be read (a retry button, not a "not found")
            $unavailable = $products === null;
            $note = $unavailable ? CatalogHtml::note(CatalogHtml::UNAVAILABLE, true, true) : CatalogHtml::note(CatalogHtml::NOT_FOUND);
            $body = View::render('catalog/product_frame', ['account' => $account, 'inner' => $note]);
            return $this->page($request, self::PRODUCT_TITLE, self::PRODUCT_DESCRIPTION, $body, self::STYLES, ['site.js'], $unavailable ? 503 : 404, $unavailable);
        }

        $want = self::all($request, 'colour')[0] ?? ''; // SF1: ?colour=<id> (shareable)
        // SF5: "You may also like" = other in-stock products of the same web category (different name), up to 8; the view hides it below 2
        $cat = trim((string) ($found['category'] ?? ''));
        $related = $cat === '' ? [] : array_slice(array_values(array_filter($products ?? [], static fn (array $p): bool => (string) ($p['category'] ?? '') === $cat && $p['name'] !== $found['name'] && (bool) $p['inStock'])), 0, 8);
        $inner = View::render('catalog/product', ['notifyContact' => $account?->email ?? '' /* v54g: prefill */, 'p' => $found, 'options' => self::otherOptions($products ?? [], $found), 'colourId' => ctype_digit($want) && strlen($want) < 10 ? (int) $want : null, 'related' => $related, 'reviews' => $this->reviewsFor((string) $found['sku']), 'offers' => array_values(array_filter($this->catalog->coupons(), static fn (array $c): bool => ($c['code'] ?? null) !== null && (($c['category'] ?? null) === null || $c['category'] === ($found['category'] ?? null))))]); // B2: offers that apply
        $crumbs = $cat !== '' && CatalogLinks::slug($cat) !== '' ? [[$cat, '/collection/' . CatalogLinks::slug($cat)]] : [['New Arrivals', '/new-arrivals']];
        $crumbs[] = [(string) $found['name'], null];
        $body = View::render('catalog/product_frame', ['account' => $account, 'inner' => $inner, 'crumbs' => $crumbs]);
        // SEO37: the product's own title; the description is the ERP short text (155 chars max), else the generic line
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($found['description'] ?? ''))) ?? '');
        $metaDesc = $text === '' ? self::PRODUCT_DESCRIPTION : (mb_strlen($text) > 155 ? rtrim(mb_substr($text, 0, 154)) . '…' : $text);
        return $this->page($request, (string) $found['name'] . ' | Pratyangi Fashions', $metaDesc, $body, self::STYLES, ['site.js', 'bag.js', 'product.js', 'pincode.js'], 200, false, self::shareMeta($request, $found));
    }

    /**
     * UI10: Open Graph + Twitter tags so WhatsApp/Facebook show a rich preview (absolute URLs).
     * shortcut: the origin comes from the Host header (escaped); switch to a configured public origin when one exists.
     * @param array<string,mixed> $p
     */
    public static function shareMeta(Request $request, array $p): string
    {
        $host = (string) ($request->header('Host') ?? '');
        $origin = (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host) === 1 ? 'http://' : 'https://') . $host;
        $abs = static fn (string $path): string => str_starts_with($path, 'http') ? $path : $origin . $path;
        $title = (string) $p['name'] . ' | Pratyangi Fashions';
        $incl = View::incl($p);
        $desc = ($incl === null ? 'Price on request' : View::rs($incl) . ' incl. of all taxes') . ' · ' . trim(self::subtitle($p) . ' · Pratyangi Fashions', ' ·');
        $tags = ['og:type' => 'product', 'og:site_name' => 'Pratyangi Fashions', 'og:title' => $title, 'og:description' => $desc,
            'og:url' => $abs(CatalogLinks::productHref((string) $p['sku'])), 'og:image' => $abs(ProductImage::url($p['imagePath'] ?? null)),
            'product:price:currency' => 'INR'];
        if ($incl !== null) {
            $tags['product:price:amount'] = number_format($incl, 2, '.', '');
        }
        $out = '';
        foreach ($tags as $k => $v) {
            $out .= '<meta property="' . $k . '" content="' . View::e($v) . '"/>';
        }
        foreach (['twitter:card' => 'summary_large_image', 'twitter:title' => $title, 'twitter:description' => $desc, 'twitter:image' => $tags['og:image']] as $k => $v) {
            $out .= '<meta name="' . $k . '" content="' . View::e($v) . '"/>';
        }
        return $out;
    }

    private const LISTING_DESCRIPTION = 'Discover the latest additions to the Pratyangi Fashions collection of handwoven silk sarees.';
    private const PRODUCT_TITLE = 'Product | Pratyangi Fashions'; // only when no product is found

    private static function collectionDescription(string $name): string
    {
        return $name . ' at Pratyangi Fashions: browse the collection and add pieces to your bag.';
    }
    private const PRODUCT_DESCRIPTION = 'See a Pratyangi Fashions product, choose an option and add it to your bag.';

    /** The web's otherOptions(): other SKUs with the same name and category, ordered by their label (colour and size) then SKU. @param list<array<string,mixed>> $products @param array<string,mixed> $selected @return list<array<string,mixed>> */
    public static function otherOptions(array $products, array $selected): array
    {
        $key = static fn (array $p): string => $p['name'] . '|' . ($p['category'] ?? 'Other');
        $mine = $key($selected);
        $out = array_values(array_filter($products, static fn (array $p): bool => $p['sku'] !== $selected['sku'] && $key($p) === $mine));
        usort($out, static fn (array $a, array $b): int => Collation::compare(self::label($a), self::label($b)) ?: Collation::compare((string) $a['sku'], (string) $b['sku']));
        return $out;
    }

    /** The colour and size as the web's mapper writes them ("Maroon · M"); the SKU when there is neither. @param array<string,mixed> $p */
    public static function subtitle(array $p): string
    {
        // STORE16b: "Fabric | Colour" only when both are known; a lone colour (or fabric) is already in the details, so nothing then
        $fabric = trim((string) ($p['fabric'] ?? ''));
        $color = trim((string) ($p['color'] ?? ''));
        return $fabric !== '' && $color !== '' ? $fabric . ' | ' . $color : '';
    }

    /** @param array<string,mixed> $p */
    public static function label(array $p): string
    {
        // an option chip tells options apart by colour and size (not the page subtitle)
        $label = implode(' · ', array_filter([(string) ($p['color'] ?? ''), (string) ($p['size'] ?? '')], static fn (string $s): bool => $s !== ''));
        return $label !== '' ? $label : (string) $p['sku'];
    }

    /** The whole catalogue in the service's order, or null when it cannot be read (the reason is never shown). @return list<array<string,mixed>>|null */
    private function products(): ?array
    {
        try {
            $result = $this->catalog->list(['category' => null, 'q' => null, 'limit' => self::MAX_PRODUCTS, 'cursor' => null]);
        } catch (\Throwable $e) {
            $this->logger?->warn('catalogue pages: catalogue unavailable', ['exception' => get_class($e)]);
            return null;
        }
        return $result['page']['nextCursor'] !== null ? null : $result['page']['products'];
    }

    /**
     * @param list<string> $styles
     * @param list<string> $scripts
     */
    private function page(Request $request, string $title, string $description, string $body, array $styles, array $scripts, int $status = 200, bool $noStore = false, string $meta = ''): Response
    {
        $response = Response::html(View::render('layout', [
            'meta' => $meta,
            'title' => $title,
            'description' => $description,
            'content' => $body,
            'styles' => $styles,
            'scripts' => $scripts,
        ]), $status);
        $token = $request->cookie(self::COOKIE);
        if ($noStore) {
            $response->setHeader('Cache-Control', 'no-store'); // a temporary failure must not be kept by a cache
        } elseif ($token !== null && $token !== '') {
            $response->setHeader('Cache-Control', 'private, no-cache'); // the header differs per visitor; no-cache (not no-store) keeps Back instant (NAV1: no secrets on catalogue pages)
        }
        if ($token !== null && $token !== '') {
            $response->appendHeader('Vary', 'Cookie');
        }
        return $response;
    }

    /** The signed-in visitor, or null. Never throws: a page must render whatever happens to the lookup. */
    private function account(?string $token): ?HeaderAccount
    {
        if ($token === null || $token === '' || $this->sessionLookup === null) {
            return null;
        }
        try {
            $row = ($this->sessionLookup)($token);
            return is_array($row) ? HeaderAccount::fromRow($row) : null;
        } catch (\Throwable $e) {
            $this->logger?->warn('catalogue pages: session lookup failed', ['exception' => get_class($e)]); // class only, never the cookie
            return null;
        }
    }

    /** Every value of a query parameter, like URLSearchParams.getAll. @return list<string> */
    private static function all(Request $request, string $name): array
    {
        $value = $request->query[$name] ?? [];
        return array_values(is_array($value) ? $value : [$value]);
    }

    /** The web's distinct(): no blanks, no repeats, sorted like localeCompare("en"). @param list<string> $values @return list<string> */
    private static function distinct(array $values): array
    {
        $unique = array_values(array_unique(array_filter($values, static fn (string $v): bool => $v !== '')));
        usort($unique, static fn (string $a, string $b): int => Collation::compare($a, $b));
        return $unique;
    }
}
