<?php
declare(strict_types=1);

namespace Pratyangi\Erp;

use Pratyangi\Support\Money;
use Pratyangi\Support\Text;

/**
 * One ERP product row -> ErpProduct, or null when the row cannot be used (it is then skipped and counted, never fatal).
 *
 * Business rules decided here (placeholders until the shop confirms them, settings ERP_PRICE_RULE and ERP_TAX_MODE):
 *  - selling price: a positive offer_price, otherwise retail_price ("retail-only": always retail_price);
 *  - tax (FIX3): the price INCLUDES GST at tax_rate (the GST inside is shown at checkout); with tax mode "none" it is ignored (0);
 *  - wholesale_price, dealer price and cost are never read.
 */
final class ErpRowMapper
{
    /** The 13 keys every row must carry, each a string or null. */
    private const KEYS = ['sku', 'name', 'category', 'fabric', 'pattern_name', 'design_model', 'color', 'size', 'mrp', 'retail_price', 'offer_price', 'tax_rate', 'image_path'];

    public static function map(mixed $raw, string $priceRule, string $taxMode): ?ErpProduct
    {
        if (!is_array($raw)) {
            return null;
        }
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $raw) || ($raw[$key] !== null && !is_string($raw[$key]))) {
                return null;
            }
        }
        $sku = Text::trim((string) $raw['sku']);
        $skuLength = Text::length($sku);
        if ($skuLength < 1 || $skuLength > 60) {
            return null;
        }
        $name = Text::trim((string) $raw['name']);
        if ($name === '') {
            return null;
        }
        $retail = Money::parseRupees($raw['retail_price']);
        $offer = Money::parseRupees($raw['offer_price']);
        $mrp = Money::parseRupees($raw['mrp']);
        if ($retail === null && $offer === null) {
            return null;
        }
        // FIX2: with tax on, a product whose tax rate cannot be read keeps taxRateBp null: listed as "Price on request", never sold
        $taxBp = $taxMode === 'none' ? 0 : Money::parseTaxRateBp($raw['tax_rate']);
        $selling = ($priceRule === 'offer-else-retail' && $offer !== null && $offer > 0) ? $offer : ($retail ?? 0);
        // STORE16: an ERP that sends "price" (ONLINE1: the MRP incl. GST) decides the selling price; the MRP is then the same figure
        $erpPrice = array_key_exists('price', $raw) && is_string($raw['price']) ? Money::parseRupees($raw['price']) : null;
        if ($erpPrice !== null && $erpPrice > 0) {
            $selling = $erpPrice;
            $mrp = $erpPrice;
        }
        // SF1: "pricing" (ERP CAT3) decides the shown price = effective_price; the MRP is struck through only while an offer is active (never a fake "was")
        $offerEnd = null;
        $pr = is_array($raw['pricing'] ?? null) ? $raw['pricing'] : null;
        $eff = $pr !== null && is_string($pr['effective_price'] ?? null) ? Money::parseRupees($pr['effective_price']) : null;
        if ($eff !== null && $eff > 0) {
            $active = ($pr['offer_active'] ?? false) === true;
            $prMrp = is_string($pr['mrp'] ?? null) ? Money::parseRupees($pr['mrp']) : null;
            $selling = $eff;
            $mrp = $active && $prMrp !== null && $prMrp > $eff ? $prMrp : $eff;
            $offerEnd = $active && is_string($pr['offer_end'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $pr['offer_end']) === 1 ? $pr['offer_end'] : null;
        }
        $images = [];
        foreach (is_array($raw['images'] ?? null) ? $raw['images'] : [] as $img) {
            if (is_string($img) && count($images) < 12) {
                $images[] = $img;
            }
        }
        $order = $raw['new_arrival_order'] ?? null;
        return new ErpProduct(
            $sku,
            $name,
            self::nonEmpty($raw['category']),
            self::nonEmpty($raw['fabric']),
            self::nonEmpty($raw['color']),
            self::nonEmpty($raw['size']),
            $mrp ?? 0,
            $selling,
            $taxBp,
            self::nonEmpty($raw['image_path']),
            self::nonEmpty($raw['online_title'] ?? null),
            self::nonEmpty($raw['description'] ?? null),
            self::nonEmpty($raw['occasion'] ?? null),
            self::nonEmpty($raw['web_category'] ?? null),
            is_int($order) && $order >= 1 && $order <= 12 && ($raw['is_new_arrival'] ?? false) === true ? $order : null,
            $images,
            \Pratyangi\Catalog\Colours::parse($raw['colours'] ?? null),
            $offerEnd,
            self::sizeGuide($raw['size_guide'] ?? null),
            is_string($raw['hsn'] ?? null) && preg_match('/^\d{4,8}$/D', trim($raw['hsn'])) === 1 ? trim($raw['hsn']) : null, // v54g: digits only
        );
    }

    /** p11b D: metres as "5.50" strings (0 < m < 20), blouse piece yes/no; all unset = null. */
    private static function sizeGuide(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $m = static fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{1,2}(\.\d{1,2})?$/D', $v) === 1 && (float) $v > 0 ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : null;
        $g = ['lengthM' => $m($raw['length_m'] ?? null), 'widthM' => $m($raw['width_m'] ?? null), 'blousePiece' => is_bool($raw['blouse_piece'] ?? null) ? $raw['blouse_piece'] : null, 'blouseLengthM' => null];
        $g['blouseLengthM'] = $g['blousePiece'] === true ? $m($raw['blouse_length_m'] ?? null) : null;
        return array_filter($g, static fn ($v): bool => $v !== null) === [] ? null : $g;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $t = Text::trim($value);
        return $t === '' ? null : $t;
    }
}
