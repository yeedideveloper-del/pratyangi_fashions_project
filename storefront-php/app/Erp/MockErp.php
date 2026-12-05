<?php
declare(strict_types=1);

namespace Pratyangi\Erp;

/**
 * Development and test ONLY (Config refuses ERP_MODE=mock in production). Reads a local JSON fixture shaped like the ERP's answers:
 *   {"products":[ {ERP product row}, ... ], "stock": {"SKU": pieces, ...}}
 * Rows go through the same ErpRowMapper as real ones, so the fixture exercises the real rules. Nothing here is real stock or a real price.
 */
final class MockErp implements ErpPort
{
    public function __construct(
        private string $file,
        private string $priceRule = 'offer-else-retail',
        private string $taxMode = 'inclusive',
    ) {
    }

    public function listProducts(?float $deadline = null): array
    {
        $data = $this->read();
        $rows = $data['products'] ?? null;
        if (!is_array($rows)) {
            throw new ErpException('the mock ERP fixture has no products list', 'bad-response');
        }
        $products = [];
        $seen = [];
        $skipped = 0;
        foreach ($rows as $raw) {
            $product = ErpRowMapper::map($raw, $this->priceRule, $this->taxMode);
            if ($product === null || isset($seen[$product->sku])) {
                $skipped++;
                continue;
            }
            $seen[$product->sku] = true;
            $products[] = $product;
        }
        return ['products' => $products, 'skipped' => $skipped];
    }

    public function getAvailability(array $skus, ?float $deadline = null): array
    {
        $data = $this->read();
        $stock = $data['stock'] ?? [];
        $out = [];
        foreach (array_unique($skus) as $sku) {
            if (is_array($stock) && isset($stock[$sku]) && is_int($stock[$sku]) && $stock[$sku] >= 0) {
                $out[$sku] = $stock[$sku];
            }
        }
        // SF1: per-colour pieces from the fixture rows' colours[], keyed "SKU@colourId" like ErpClient
        foreach (is_array($data['products'] ?? null) ? $data['products'] : [] as $row) {
            if (is_array($row) && is_string($row['sku'] ?? null) && in_array($row['sku'], $skus, true)) {
                foreach (\Pratyangi\Catalog\Colours::parse($row['colours'] ?? null) as $c) {
                    $out[\Pratyangi\Catalog\Colours::key($row['sku'], $c['id'])] = $c['available'];
                }
            }
        }
        return $out;
    }

    /** STORE16: the fixture's "banners" rows (same shape as the ERP's), checked like real ones. */
    public function listBanners(?float $deadline = null): array
    {
        $rows = $this->read()['banners'] ?? [];
        return ErpBannerMapper::mapAll(is_array($rows) ? $rows : []);
    }

    /** A fixture ERP accepts every order and invents an id. Only for development and tests (Config refuses ERP_MODE=mock in production). */
    public function createOrder(array $order): array
    {
        return ["erpOrderId" => 1, "erpOrderNo" => $order["orderNo"], "status" => "ALLOCATED", "duplicate" => false];
    }

    public function cancelOrder(string $orderNo, bool $refunded): string
    {
        return 'cancelled';
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        $text = is_file($this->file) ? file_get_contents($this->file) : false;
        $data = $text === false ? null : json_decode($text, true);
        if (!is_array($data)) {
            throw new ErpException('the mock ERP fixture file is missing or is not valid JSON', 'bad-response');
        }
        return $data;
    }
}
