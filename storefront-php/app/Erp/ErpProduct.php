<?php
declare(strict_types=1);

namespace Pratyangi\Erp;

/**
 * A sellable item as the website needs it. The ERP owns every field. Money is whole paise; wholesale, dealer and cost prices
 * are never read. The selling price does NOT include tax; taxRateBp (1800 = 18.00%) is added on top at checkout.
 */
final class ErpProduct
{
    public function __construct(
        public readonly string $sku,
        public readonly string $name,
        public readonly ?string $category,
        public readonly ?string $fabric,
        public readonly ?string $color,
        public readonly ?string $size,
        public readonly int $mrpPaise,
        public readonly int $sellingPricePaise,
        public readonly ?int $taxRateBp, // FIX2: null = the ERP gave no usable rate: shown as "Price on request", refused at checkout
        public readonly ?string $imagePath,
        // STORE16 (ERP ONLINE1): what the shop wrote for the website. Optional so an older ERP still works.
        public readonly ?string $onlineTitle = null,
        public readonly ?string $description = null,
        public readonly ?string $occasion = null,
        public readonly ?string $webCategory = null,
        public readonly ?int $newArrivalOrder = null, // 1..12 = pinned new arrival
        /** @var list<string> ordered pictures, photo 1 = main (still unchecked: CatalogMapper keeps only safe paths) */
        public readonly array $images = [],
        /** SF1: Colours::parse() rows; [] = no colours (old behaviour) */
        public readonly array $colours = [],
        public readonly ?string $offerEnd = null, // SF1: YYYY-MM-DD while an offer is active
        /** p11b D: ['lengthM'=>?string,'widthM'=>?string,'blousePiece'=>?bool,'blouseLengthM'=>?string]; null = nothing set */
        public readonly ?array $sizeGuide = null,
        public readonly ?string $hsn = null, // v54g: HSN from the ERP (Shiprocket order data)
    ) {
    }
}
