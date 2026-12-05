<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

use Pratyangi\Erp\ErpProduct;
use Pratyangi\Support\Money;

/**
 * What the website may know about a sellable item: 12 contract keys + STORE16 images, description, occasion, newArrival; one entry per ERP SKU (no grouping yet).
 * Wholesale/cost prices never appear, and stock is only a capped quantity.
 */
final class CatalogMapper
{
    public const MAX_REPORTED_QUANTITY = 10;
    /** The keys GET /catalog/products returns (docs/API_CONTRACT.md), in order. */
    public const CONTRACT_KEYS = ['sku', 'name', 'category', 'fabric', 'color', 'size', 'price', 'mrp', 'taxPercent', 'imagePath', 'inStock', 'availableQuantity'];
    /** Rs 10,00,000: a sanity bound against bad ERP data. An item priced above it (or at 0) is left out. */
    public const MAX_PRICE_PAISE = 100000000;

    public static function isSellable(ErpProduct $p): bool
    {
        return $p->sellingPricePaise > 0 && $p->sellingPricePaise <= self::MAX_PRICE_PAISE;
    }

    /** @return array<string,mixed> */
    public static function toDto(ErpProduct $p, int $pieces): array
    {
        // SF1: with colours the stock is the colours' online pieces and the cover is the first colour with stock
        $cover = Colours::pick($p->colours);
        if ($p->colours !== []) {
            $pieces = array_sum(array_column($p->colours, 'available'));
        }
        $pieces = max($pieces, 0);
        // an MRP that is missing, invalid, above the price bound or below the selling price cannot be a real discount
        $mrpUsable = $p->mrpPaise >= $p->sellingPricePaise && $p->mrpPaise <= self::MAX_PRICE_PAISE;
        $images = array_values(array_unique(array_filter(array_map(self::verifiedImagePath(...), $p->images))));
        if ($cover !== null && $cover['photos'] !== []) {
            $images = array_column($cover['photos'], 'url');
        }
        if ($images === [] && ($main = self::verifiedImagePath($p->imagePath)) !== null) {
            $images = [$main];
        }
        return [
            'sku' => $p->sku,
            'name' => $p->onlineTitle ?? $p->name, // STORE16: the website title the shop wrote (ERP ONLINE1); the internal name only for an older ERP
            'category' => $p->webCategory ?? $p->category, // STORE16: the website category drives menus and /collection pages
            'erpCategory' => $p->category, // p12 A2: the ERP's own category (Saree/Sarees = size guide tab), not the website one
            'fabric' => $p->fabric,
            'color' => $p->color,
            'size' => $p->size,
            'price' => Money::hundredths($p->sellingPricePaise),
            'mrp' => Money::hundredths($mrpUsable ? $p->mrpPaise : $p->sellingPricePaise),
            'taxPercent' => $p->taxRateBp === null ? null : Money::hundredths($p->taxRateBp),
            'imagePath' => $images[0] ?? null, // photo 1 = main
            'inStock' => $pieces > 0,
            'availableQuantity' => min($pieces, self::MAX_REPORTED_QUANTITY),
            'images' => $images,
            'description' => $p->description,
            'occasion' => $p->occasion,
            'newArrival' => $p->newArrivalOrder,
            'colours' => $p->colours,
            'offerEnd' => $p->offerEnd,
            'sizeGuide' => $p->sizeGuide,
            'hsn' => $p->hsn, // v54g
        ];
    }

    /** Only picture files under uploads/products/ are exposed; URLs, other folders, other file types and ".." segments are dropped. */
    public static function verifiedImagePath(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $shape = '/^uploads\/products\/[A-Za-z0-9_-][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$/D';
        return preg_match($shape, $path) === 1 && preg_match('/\.(?:jpe?g|png|webp|gif|avif)$/Di', $path) === 1 ? $path : null;
    }

    /** Builds the cached list: sellable items only, with stock, sorted by name then SKU. @param list<ErpProduct> $products @param array<string,int> $availability @return list<array<string,mixed>> */
    public static function buildList(array $products, array $availability): array
    {
        $dtos = [];
        foreach ($products as $p) {
            if (self::isSellable($p)) {
                $dtos[] = self::toDto($p, $availability[$p->sku] ?? 0);
            }
        }
        usort($dtos, static fn (array $a, array $b): int => Collation::compare($a['name'], $b['name']) ?: Collation::compare($a['sku'], $b['sku']));
        return $dtos;
    }
}
