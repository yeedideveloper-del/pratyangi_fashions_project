<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Catalog\CatalogMapper;

use Pratyangi\Catalog\Colours;
use Pratyangi\Erp\ErpException;
use Pratyangi\Erp\ErpNotConfiguredException;
use Pratyangi\Erp\ErpPort;

/**
 * Prices a bag from the ERP at this moment (never from the browser): offer-else-retail price per unit, tax added on top line by line
 * (floor((unit x qty x rateBp + 5000) / 10000) paise, all integers), the same rule as the web's lib/pricing.ts.
 */
final class OrderPricer
{
    public const MAX_PRICE_PAISE = 100000000;
    public const MAX_ORDER_PAISE = 2000000000;

    /**
     * @param list<array{sku:string,quantity:int}> $rawLines already shape-checked: 1 to 20 lines, quantity 1 to 10
     * @return array{lines:list<array{sku:string,name:string,quantity:int,unitPricePaise:int,taxRateBp:int,taxPaise:int}>,itemsTotalPaise:int,taxPaise:int,totalPaise:int} taxPaise = GST INSIDE the prices; totalPaise = itemsTotalPaise
     * @throws \Pratyangi\Http\ApiException
     */
    public static function price(ErpPort $erp, array $rawLines): array
    {
        $wanted = [];
        foreach ($rawLines as $line) {
            $wanted[$line['sku']] = ($wanted[$line['sku']] ?? 0) + $line['quantity']; // the same SKU twice becomes one line
        }
        if (max($wanted) > 10) {
            throw OrderProblem::invalid('You can order up to 10 of one item.');
        }
        try {
            $products = $erp->listProducts()['products'];
        } catch (ErpException|ErpNotConfiguredException) {
            throw OrderProblem::erpUnavailable();
        }
        $bySku = [];
        foreach ($products as $p) {
            $bySku[$p->sku] = $p;
        }
        // SF1: a line key "SKU@colourId" is priced as its product; the colour must belong to it. Its name says the colour.
        $colourName = [];
        $colourPhoto = []; // P4: the ordered colour's own photo, stored on the line
        foreach (array_keys($wanted) as $key) {
            [$base, $colourId] = Colours::split((string) $key);
            if ($colourId !== null && isset($bySku[$base])) {
                $c = Colours::pick($bySku[$base]->colours, $colourId);
                if ($c === null || $c['id'] !== $colourId) {
                    throw OrderProblem::invalid('That colour is not available for this item. Please choose it again.');
                }
                $colourName[$key] = $c['name'];
                $colourPhoto[$key] = $c['photos'][0]['url'] ?? null;
            }
            if (!isset($bySku[$base])) {
                continue;
            }
            $bySku[$key] = $bySku[$base];
        }
        $missing = array_values(array_filter(array_keys($wanted), static fn (string $sku): bool => !isset($bySku[$sku])));
        if ($missing !== []) {
            throw OrderProblem::unknownSku($missing);
        }
        $unpriced = array_values(array_filter(array_keys($wanted), static fn (string $sku): bool => $bySku[$sku]->taxRateBp === null || $bySku[$sku]->sellingPricePaise < 1 ||$bySku[$sku]->sellingPricePaise > self::MAX_PRICE_PAISE));
        if ($unpriced !== []) {
            throw OrderProblem::priceUnavailable($unpriced);
        }
        $lines = [];
        $items = 0;
        $tax = 0;
        foreach ($wanted as $sku => $quantity) {
            $sku = (string) $sku;
            $p = $bySku[$sku];
            // FIX3: the ERP price includes GST: the customer pays price x quantity; the GST inside is worked out per line
            $lineTax = \Pratyangi\Support\Gst::inside($p->sellingPricePaise * $quantity, $p->taxRateBp);
            $lines[] = ['sku' => $sku, 'name' => self::title($p->onlineTitle ?? $p->name, $colourName[$sku] ?? null), /* P3: the website title the bag shows (ERP ONLINE1) */ 'onlineTitle' => $p->onlineTitle ?? $p->name, 'imagePath' => $colourPhoto[$sku] ?? CatalogMapper::verifiedImagePath($p->imagePath), 'quantity' => $quantity, 'unitPricePaise' => $p->sellingPricePaise, 'taxRateBp' => $p->taxRateBp, 'taxPaise' => $lineTax];
            $items += $p->sellingPricePaise * $quantity;
            $tax += $lineTax;
        }
        if ($items > self::MAX_ORDER_PAISE) {
            throw OrderProblem::invalid('This order is too large to place online. Please contact the shop.');
        }
        return ['lines' => $lines, 'itemsTotalPaise' => $items, 'taxPaise' => $tax, 'totalPaise' => $items];
    }

    /** P7: the customer-facing line title: the ERP online title, plus " (Colour)" only when the title does not already say the colour. */
    public static function title(string $title, ?string $colour): string
    {
        $title = trim($title);
        return $colour === null || $colour === '' || stripos($title, $colour) !== false ? $title : $title . ' (' . $colour . ')';
    }
}
