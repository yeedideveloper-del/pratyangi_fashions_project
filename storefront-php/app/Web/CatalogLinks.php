<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Catalog\CatalogService;

/** The addresses of the catalogue pages, built in one place like the web's lib/catalog.ts (productHref, catalogLink). */
final class CatalogLinks
{
    /** Where "View bag" and the header bag icon go. */
    public const BAG = '/bag';

    /** /product?sku=<encodeURIComponent(sku)>. Not yet HTML-escaped: pass it through View::e when printing it. */
    public static function productHref(string $sku): string
    {
        // encodeURIComponent keeps ! * ' ( ) as they are; rawurlencode does not
        return '/product?sku=' . strtr(rawurlencode($sku), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);
    }

    /** p19: 6-char code for an SMS link (https://pratyangi.com/p/XXXXXX = 30 chars); the colour is inside the code. */
    public static function shortCode(string $sku, int $colourId = 0): string
    {
        return substr(strtr(base64_encode(hash('sha256', $sku . '@' . $colourId, true)), '+/', '-_'), 0, 6);
    }

    /** p19: the product page a /p/ code points to (+ colour); null = no such product now. */
    public static function fromShortCode(string $code): ?string
    {
        if (self::$catalog === null || preg_match('/^[A-Za-z0-9_-]{6}$/D', $code) !== 1) {
            return null;
        }
        try {
            $all = self::$catalog->allProducts();
        } catch (\Throwable) {
            return null;
        }
        foreach ($all as $p) {
            $sku = (string) $p['sku'];
            if (hash_equals(self::shortCode($sku), $code)) {
                return self::productHref($sku);
            }
            foreach (is_array($p['colours'] ?? null) ? $p['colours'] : [] as $c) {
                if (is_array($c) && hash_equals(self::shortCode($sku, (int) ($c['id'] ?? 0)), $code)) {
                    return self::productHref($sku) . '&colour=' . (int) $c['id'];
                }
            }
        }
        return null;
    }

    private static ?CatalogService $catalog = null;

    /** App gives the links the catalogue (cached) so a link can be checked against it. */
    public static function init(?CatalogService $catalog): void
    {
        self::$catalog = $catalog;
    }

    /**
     * Where a footer collection goes: its listing ($fabric '' = all of New Arrivals); when the catalogue has no product of that fabric (or the
     * collection has none, $fabric null) the search for its name; null when that finds nothing either, so the link is not shown.
     * An unreadable catalogue changes nothing: the plain link stays.
     */
    public static function collectionLink(string $name, ?string $fabric): ?string
    {
        if ($fabric === '') {
            return self::catalogLink();
        }
        $plain = $fabric === null ? '/search?q=' . rawurlencode($name) : self::catalogLink($fabric);
        if (self::$catalog === null) {
            return $plain;
        }
        try {
            if ($fabric !== null && self::matching($fabric, static fn (array $p): bool => ($p['fabric'] ?? null) === $fabric)) {
                return $plain;
            }
            return self::matching($name, static fn (): bool => true) ? '/search?q=' . rawurlencode($name) : null;
        } catch (\Throwable) {
            return $plain;
        }
    }

    /** STORE16: the website categories the ERP offers (ONLINE1), grouped as in the approved menu. */
    public const WEB_MENU = [
        'WOMEN' => ['Half Sarees', 'Uppada', 'Banarasi', 'Kanchipuram Pattu', 'Dharmavaram', 'Soft Silk', 'Bridal Sarees', 'Gadwal'],
        'MEN' => ['Men’s Ethnic Wear'],
        'JEWELLERY' => ['Jewellery', 'Accessories'],
    ];

    /**
     * STORE16 + SF8: the Shop menu: the fixed Figma list (link /collection/<slug>; empty = "Coming soon" page) + MORE for other ERP categories.
     * The ERP spells Men's with a straight apostrophe; both spellings match (by slug). @return list<array{0:string,1:list<array{0:string,1:string}>}>
     */
    public static function menu(): array
    {
        $cats = self::$catalog?->categories() ?? [];
        if ($cats !== []) { // B3 (p14): the ERP's list (already in menu order); hidden or 0-product categories are left out, so are empty groups
            $groups = [];
            foreach ($cats as $c) {
                if ($c['visible']) { // p19: 0 products = shown disabled ('' href, "Coming soon"); only owner-hidden ones stay out
                    $groups[strtoupper($c['group'])][] = [$c['name'], $c['count'] > 0 ? '/collection/' . $c['slug'] : ''];
                }
            }
            return array_map(null, array_keys($groups), array_values($groups));
        }
        $have = self::collections();
        $groups = [];
        foreach (self::WEB_MENU as $title => $names) {
            $links = [];
            foreach ($names as $name) { // SF8: the fixed Figma list always shows; an empty one opens "Coming soon"
                $links[] = [$name, '/collection/' . self::slug($name)];
            }
            if ($links !== []) {
                $groups[] = [$title, $links];
            }
        }
        // SF5: a web category the ERP has products in but the fixed menu does not list still shows (auto); none -> no group
        $known = array_map([self::class, 'slug'], array_merge(...array_values(self::WEB_MENU)));
        $more = [];
        foreach ($have as $slug => $name) {
            if (!in_array($slug, $known, true)) {
                $more[] = [$name, '/collection/' . $slug];
            }
        }
        if ($more !== []) {
            $groups[] = ['MORE', $more];
        }
        return $groups;
    }

    /** p19: ' href="..."' for a link, or the disabled "Coming soon" state for '' (a category with 0 products). */
    /** EP3: where a "Shop Our Sarees" tile goes: category page, ?fabric=/?occasion= listing, or the piece's product page with its colour selected. Not yet HTML-escaped. */
    public static function tileHref(array $t): string
    {
        return match ($t['type']) {
            'category' => self::menuLink($t['value']),
            'saree' => self::productHref($t['value']) . '&colour=' . (int) $t['colour'],
            default => '/new-arrivals?' . $t['type'] . '=' . rawurlencode($t['value']),
        };
    }

    /** EP3: the first $n available saree pieces of the active section, in the ERP's order; [] when off, none or the ERP cannot be read. */
    public static function sareePieces(int $n): array
    {
        return array_slice(array_values(array_filter(self::$catalog?->shopSarees()['tiles'] ?? [], static fn (array $t): bool => $t['type'] === 'saree')), 0, $n);
    }

    public static function hrefAttr(string $href): string
    {
        return $href === '' ? ' aria-disabled="true" data-pf-soon' : ' href="' . htmlspecialchars($href, ENT_QUOTES) . '"';
    }

    /** P8: the Shop menu's link for this name (matched by slug); not in the menu -> the New Arrivals listing. */
    public static function menuLink(string $name): string
    {
        foreach (self::menu() as [, $links]) {
            foreach ($links as [$label, $href]) {
                if (self::slug($label) === self::slug($name)) {
                    return $href;
                }
            }
        }
        return self::catalogLink();
    }

    /** B3 (p14): is this category in the Shop menu? Without the ERP's list everything shows (the fixed menu). */
    public static function shown(string $name): bool
    {
        if ((self::$catalog?->categories() ?? []) === []) {
            return true;
        }
        foreach (self::menu() as [, $links]) {
            foreach ($links as [$label]) {
                if (self::slug($label) === self::slug($name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** p15: a category the ERP has hidden (its /collection page is a 404). */
    public static function hidden(string $slug): bool
    {
        foreach (self::$catalog?->categories() ?? [] as $c) {
            if ($c['slug'] === $slug && !$c['visible']) {
                return true;
            }
        }
        return false;
    }

    /** p15: shown categories that have no fixed home tile (they get the placeholder photo). @param list<string> $tiled @return list<array{0:string,1:string}> */
    public static function untiled(array $tiled): array
    {
        $have = array_map([self::class, 'slug'], $tiled);
        $out = [];
        foreach (self::menu() as [, $links]) {
            foreach ($links as [$label, $href]) {
                if (!in_array(self::slug($label), $have, true)) {
                    $out[] = [$label, $href];
                }
            }
        }
        return (self::$catalog?->categories() ?? []) === [] ? [] : $out;
    }

    public static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }

    /** slug => category name for every category the catalogue has a product in (empty when it cannot be read). */
    public static function collections(): array
    {
        if (self::$catalog === null) {
            return [];
        }
        try {
            $out = [];
            foreach (self::$catalog->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] as $p) {
                $name = trim((string) ($p['category'] ?? ''));
                if (self::slug($name) !== '') {
                    $out[self::slug($name)] = $name;
                }
            }
            ksort($out);
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param \Closure(array<string,mixed>):bool $ok */
    private static function matching(string $q, \Closure $ok): bool
    {
        foreach (self::$catalog->list(['category' => null, 'q' => $q, 'limit' => 100, 'cursor' => null])['page']['products'] as $p) {
            if ($ok($p)) {
                return true;
            }
        }
        return false;
    }

    /** /new-arrivals with a fabric or an occasion ticked (URLSearchParams spelling: a space is "+"). */
    public static function catalogLink(?string $fabric = null, ?string $occasion = null): string
    {
        $params = [];
        if ($fabric !== null && $fabric !== '') {
            $params[] = 'fabric=' . self::form($fabric);
        }
        if ($occasion !== null && $occasion !== '') {
            $params[] = 'occasion=' . self::form($occasion);
        }
        return $params === [] ? '/new-arrivals' : '/new-arrivals?' . implode('&', $params);
    }

    private static function form(string $value): string
    {
        return strtr(urlencode($value), ['%2A' => '*']);
    }
}
