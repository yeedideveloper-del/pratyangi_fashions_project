<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

use Pratyangi\Erp\ErpNotConfiguredException;
use Pratyangi\Erp\ErpPort;
use Pratyangi\Http\ApiException;
use Pratyangi\Support\Logger;
use Pratyangi\Support\Text;

/** The catalogue list: asks the ERP (products, then stock) through the cache, filters, pages. */
final class CatalogService
{
    /** An ERP refresh that has not finished by then counts as failed. */
    public const REFRESH_SECONDS = 10;

    public function __construct(
        private ErpPort $erp,
        private CatalogCache $cache,
        private ?Logger $logger = null,
        private float $refreshSeconds = self::REFRESH_SECONDS,
        private ?CatalogCache $bannerCache = null, // STORE16: banners have their own copy (same TTL)
        private ?CatalogCache $couponCache = null, // B2 (p9): the ERP's live coupons (same TTL); null = coupons off
        private ?CatalogCache $categoryCache = null, // B3 (p14): the ERP's web categories (same TTL)
        private ?CatalogCache $sareeCache = null, // p25: "Shop Our Sarees" (same TTL)
        private ?CatalogCache $homeCache = null, // v54f: custom home sections (60 s)
    ) {
    }

    /** p25: the ERP's "Shop Our Sarees" section; null = off, empty, no ERP or unreadable (the home page then shows "Shop by Category"). @return ?array{title:string,tiles:list<array{name:string,image:string,type:string,value:string}>} */
    public function shopSarees(): ?array
    {
        if ($this->sareeCache === null || !method_exists($this->erp, 'shopSarees')) {
            return null;
        }
        try {
            $s = $this->sareeCache->get(fn (): array => $this->erp->shopSarees(microtime(true) + $this->refreshSeconds))['products'];
            return ($s['active'] ?? false) === true && ($s['tiles'] ?? []) !== [] ? ['title' => $s['title'], 'tiles' => $s['tiles']] : null;
        } catch (\Throwable $e) {
            $this->logger?->warn('shop sarees could not be read', ['exception' => get_class($e)]);
            return null;
        }
    }

    /** v54f: the ERP's custom home sections: each saree is the cached catalogue card (shown in the chosen colour). No ERP, no cache, a failure or fewer than 2 cards = [] (the page is exactly as before). @return list<array{title:string,subtitle:string,products:list<array<string,mixed>>,more:bool}> */
    public function homeSections(): array
    {
        if ($this->homeCache === null || !method_exists($this->erp, 'homeSections')) {
            return [];
        }
        try {
            $secs = $this->homeCache->get(fn (): array => $this->erp->homeSections(microtime(true) + $this->refreshSeconds))['products'];
            $by = [];
            foreach ($secs === [] ? [] : $this->allProducts() as $p) {
                $by[$p['sku']] = $p;
            }
            $out = [];
            foreach ($secs as $s) {
                $cards = [];
                foreach ($s['items'] as $i) {
                    if (($p = $by[$i['sku']] ?? null) !== null && $p['inStock']) {
                        $cards[] = self::inColour($p, $i['colour']);
                    }
                }
                if (count($cards) >= 2) {
                    $out[] = ['title' => $s['title'], 'subtitle' => $s['subtitle'], 'products' => $cards, 'more' => $s['total'] > count($cards)];
                }
            }
            return $out;
        } catch (\Throwable $e) {
            $this->logger?->warn('home sections could not be read', ['exception' => get_class($e)]);
            return [];
        }
    }

    /** v54f: the card's cover becomes the chosen colour (when it exists with photos). @param array<string,mixed> $p @return array<string,mixed> */
    private static function inColour(array $p, int $colour): array
    {
        foreach ($p['colours'] ?? [] as $k => $c) {
            if ($c['id'] === $colour && $c['photos'] !== []) {
                $p['colours'] = array_merge([$c], array_slice($p['colours'], 0, $k), array_slice($p['colours'], $k + 1));
                $p['images'] = array_column($c['photos'], 'url');
                $p['imagePath'] = $p['images'][0];
                break;
            }
        }
        return $p;
    }

    /** STORE16: the active homepage banners; [] when there are none, no banner cache, or the ERP cannot be read (the home page never fails for them). @return list<array<string,string>> */
    public function banners(): array
    {
        if ($this->bannerCache === null) {
            return [];
        }
        try {
            return $this->bannerCache->get(fn (): array => $this->erp->listBanners(microtime(true) + $this->refreshSeconds))['products'];
        } catch (\Throwable $e) {
            $this->logger?->warn('banners could not be read', ['exception' => get_class($e)]);
            return [];
        }
    }

    /** B3 (p14): the ERP's web categories in menu order; [] when there is no list or it cannot be read (the fixed menu is used then). @return list<array<string,mixed>> */
    public function categories(): array
    {
        if ($this->categoryCache === null || !method_exists($this->erp, 'listCategories')) {
            return [];
        }
        try {
            return $this->categoryCache->get(fn (): array => $this->erp->listCategories(microtime(true) + $this->refreshSeconds))['products'];
        } catch (\Throwable $e) {
            $this->logger?->warn('categories could not be read', ['exception' => get_class($e)]);
            return [];
        }
    }

    /** B2 (p9): the ERP's live coupons; [] when off or unreadable (pages never fail for them). @return list<array<string,mixed>> */
    public function coupons(): array
    {
        if ($this->couponCache === null || !$this->erp instanceof \Pratyangi\Erp\ErpClient) {
            return [];
        }
        try {
            return $this->couponCache->get(fn (): array => $this->erp->listCoupons(microtime(true) + $this->refreshSeconds))['products'];
        } catch (\Throwable $e) {
            $this->logger?->warn('coupons could not be read', ['exception' => get_class($e)]);
            return [];
        }
    }

    /**
     * @param array{category:?string,q:?string,limit:int,cursor:?string} $query already validated
     * @return array{page:array{products:list<array<string,mixed>>,total:int,nextCursor:?string},maxAge:int}
     */
    /** p19: every product in the cached catalogue (for /p/ short links). @return list<array<string,mixed>> */
    public function allProducts(): array
    {
        return $this->cache->get(fn (): array => $this->load())['products'];
    }

    public function list(array $query): array
    {
        try {
            $all = $this->cache->get(fn (): array => $this->load());
        } catch (ErpNotConfiguredException) {
            throw ApiException::unavailable('The catalogue is not available yet. Please try again later.');
        }
        $wantedCategory = ($query['category'] ?? null) !== null && $query['category'] !== '' ? Text::lower($query['category']) : null;
        $needle = ($query['q'] ?? null) !== null && $query['q'] !== '' ? self::tokens($query['q']) : null;
        $matches = [];
        $rank = [];
        foreach ($all['products'] as $item) {
            if ($wantedCategory !== null && ($item['category'] === null || Text::lower($item['category']) !== $wantedCategory)) {
                continue;
            }
            if ($needle !== null) {
                $score = self::score($item, $needle);
                if ($score === null) {
                    continue;
                }
                $rank[count($matches)] = $score;
            }
            $matches[] = $item;
        }
        if ($needle !== null) { // best first; equal scores keep the catalogue order
            $order = array_keys($matches);
            usort($order, static fn (int $a, int $b): int => [$rank[$a], $a] <=> [$rank[$b], $b]);
            $matches = array_map(static fn (int $i): array => $matches[$i], $order);
        }
        $start = $query['cursor'] !== null ? (int) $query['cursor'] : 0;
        $end = $start + $query['limit'];
        return [
            'page' => [
                'products' => array_slice($matches, $start, $query['limit']),
                'total' => count($matches),
                'nextCursor' => $end < count($matches) ? (string) $end : null,
            ],
            'maxAge' => $all['maxAge'],
        ];
    }

    /** One ERP refresh: product pages, then stock for the sellable ones. @return list<array<string,mixed>> */
    private function load(): array
    {
        $deadline = microtime(true) + $this->refreshSeconds;
        $listed = $this->erp->listProducts($deadline);
        if ($listed['skipped'] > 0) {
            $this->logger?->warn('the ERP sent product rows that were unusable or repeated, and they were skipped', ['skipped' => $listed['skipped']]);
        }
        $sellable = array_values(array_filter($listed['products'], static fn ($p): bool => CatalogMapper::isSellable($p)));
        $availability = $this->erp->getAvailability(array_map(static fn ($p): string => $p->sku, $sellable), $deadline);
        return CatalogMapper::buildList($sellable, $availability);
    }

    /** Lower-case words of a text; a typed query keeps only words of 2+ characters. @return list<string> */
    private static function tokens(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', Text::lower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Every typed word (2+ characters) must start a word of the name, fabric, category or colour. Lower is better:
     * 0 name starts with it, 1 a name word, 2 fabric/category, 3 colour; an item scores its worst word. Null = no match.
     * shortcut: catalogue items carry no tags, so tags are not searched; add them here when the ERP sends them.
     * @param array<string,mixed> $item @param list<string> $words
     */
    private static function score(array $item, array $words): ?int
    {
        $words = array_values(array_filter($words, static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 2));
        if ($words === []) {
            return null;
        }
        $worst = 0;
        foreach ($words as $w) {
            $best = null;
            foreach (['name', 'fabric', 'category', 'color'] as $field) {
                foreach (is_string($item[$field] ?? null) ? self::tokens($item[$field]) : [] as $pos => $token) {
                    if (str_starts_with($token, $w)) {
                        $best = min($best ?? 9, $field === 'name' ? ($pos === 0 ? 0 : 1) : ($field === 'color' ? 3 : 2));
                    }
                }
            }
            if ($best === null) {
                return null;
            }
            $worst = max($worst, $best);
        }
        return $worst;
    }
}
