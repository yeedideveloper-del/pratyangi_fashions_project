<?php
declare(strict_types=1);

namespace Pratyangi\Erp;

use Pratyangi\Support\Logger;
use Pratyangi\Support\Money;

/**
 * The real ERP adapter (ERP_MODE=http). Server to server only: the key never reaches a browser, and a browser never calls the ERP.
 *   GET  api/catalog_products.php?limit=200&after_id=<n>   products, paged by next_cursor
 *   POST api/catalog_stock.php  {"skus":[...],"warehouse":"..."}   available pieces, batches of 100
 * Every answer is checked before use. A bad envelope fails the whole call; a single bad product row is skipped and counted.
 * Error messages never contain the API key or the ERP's raw answer. Redirects are refused (they would carry the key elsewhere).
 */
final class ErpClient implements ErpPort
{
    private const PAGE_LIMIT = 200;
    private const MAX_PAGES = 200;
    private const STOCK_BATCH = 100;
    public const MAX_BODY_BYTES = 8000000;

    private string $baseUrl;

    public function __construct(
        string $baseUrl,
        private string $apiKey,
        private ?string $warehouse = null,
        private string $priceRule = 'offer-else-retail',
        private string $taxMode = 'inclusive',
        private int $timeoutMs = 8000,
        private ?string $caBundle = null,
        private ?Logger $logger = null,
        private ?string $orderApiKey = null,
        private string $orderEnv = 'LIVE', // EP3q: ORDER_SOURCE; STAGING marks test orders in the ERP
    ) {
        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $scheme = strtolower((string) parse_url($this->baseUrl, PHP_URL_SCHEME));
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new \InvalidArgumentException('ERP_BASE_URL must be an http(s) address');
        }
    }

    public function listProducts(?float $deadline = null): array
    {
        $products = [];
        $seen = [];
        $skipped = 0;
        $after = '0';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $reply = $this->call('GET', 'api/catalog_products.php', ['limit' => self::PAGE_LIMIT, 'after_id' => $after], null, $deadline);
            $body = $this->expectOk($reply, 'product list');
            $rows = $body['products'] ?? null;
            $cursor = $body['next_cursor'] ?? null;
            if (!is_array($rows) || !array_key_exists('next_cursor', $body) || ($cursor !== null && (!is_string($cursor) || preg_match('/^\d{1,10}$/D', $cursor) !== 1))) {
                throw new ErpException('the ERP\'s product list answer was not in the agreed format', 'bad-response');
            }
            foreach ($rows as $raw) {
                $product = ErpRowMapper::map($raw, $this->priceRule, $this->taxMode);
                if ($product === null || isset($seen[$product->sku])) {
                    $skipped++;
                    continue;
                }
                $seen[$product->sku] = true;
                if ($product->taxRateBp === null) {
                    $this->logger?->channel('erp')->warn('erp product without tax rate: price on request', ['sku' => $product->sku]);
                }
                $products[] = $product;
            }
            if ($cursor === null) {
                return ['products' => $products, 'skipped' => $skipped];
            }
            // a cursor that does not move forward would loop for ever
            if ((int) $cursor <= (int) $after) {
                throw new ErpException('the ERP\'s page cursor did not advance', 'bad-response');
            }
            $after = $cursor;
        }
        throw new ErpException('the ERP\'s catalogue is larger than this adapter will read', 'bad-response');
    }

    /** STORE16: GET api/catalog_banners.php (active banners only, same key). */
    public function listBanners(?float $deadline = null): array
    {
        $body = $this->expectOk($this->call('GET', 'api/catalog_banners.php', [], null, $deadline), 'banner list');
        if (!is_array($body['banners'] ?? null)) {
            throw new ErpException('the ERP\'s banner answer was not in the agreed format', 'bad-response');
        }
        return ErpBannerMapper::mapAll($body['banners']);
    }

    /** B3 (p14): GET api/catalog_categories.php. Rows with an unknown group or a bad name are left out; the slug is made here. @return list<array{group:string,name:string,slug:string,sort:int,count:int,visible:bool}> */
    public function listCategories(?float $deadline = null): array
    {
        $body = $this->expectOk($this->call('GET', 'api/catalog_categories.php', [], null, $deadline), 'category list');
        $out = [];
        foreach (is_array($body['categories'] ?? null) ? $body['categories'] : [] as $c) {
            $name = is_array($c) && is_string($c['name'] ?? null) ? trim($c['name']) : '';
            $slug = \Pratyangi\Web\CatalogLinks::slug($name);
            if ($slug === '' || mb_strlen($name) > 40 || !in_array($c['group'] ?? null, ['Women', 'Men', 'Jewellery', 'Accessories'], true)) {
                continue;
            }
            $out[] = ['group' => $c['group'], 'name' => $name, 'slug' => $slug, 'sort' => (int) ($c['sort'] ?? 0), 'count' => max(0, (int) ($c['count'] ?? 0)), 'visible' => ($c['visible'] ?? false) === true];
        }
        return $out;
    }

    /** v54: GET api/shipping_rates.php (same key): {zones:{A:{first,extra}..E}, freeAbove, fallback, fallbackDays} in rupees; checked by Shipping\Rates::clean. */
    public function shippingRates(?float $deadline = null): array
    {
        return $this->expectOk($this->call('GET', 'api/shipping_rates.php', [], null, $deadline ?? microtime(true) + 3), 'shipping rates');
    }

    /** p25: GET api/catalog_shop_sarees.php (same key). Tiles with an unsafe picture path, an unknown link type or a bad name are left out. EP3: type "saree" = one piece: value = SKU, colour = colour id (int > 0). @return array{active:bool,title:string,tiles:list<array{name:string,image:string,type:string,value:string,colour?:int}>} */
    public function shopSarees(?float $deadline = null): array
    {
        $body = $this->expectOk($this->call('GET', 'api/catalog_shop_sarees.php', [], null, $deadline), 'shop sarees');
        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        $tiles = [];
        foreach (is_array($body['tiles'] ?? null) ? $body['tiles'] : [] as $t) {
            $name = is_array($t) && is_string($t['name'] ?? null) ? trim($t['name']) : '';
            $img = is_array($t) && is_string($t['image_url'] ?? null) ? $t['image_url'] : '';
            $type = $t['link']['type'] ?? null;
            $value = is_string($t['link']['value'] ?? null) ? trim($t['link']['value']) : '';
            $colour = $t['link']['colour'] ?? null;
            if ($name === '' || mb_strlen($name) > 60 || preg_match('/^uploads\/sarees\/[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:jpe?g|png|webp)$/Di', $img) !== 1
                || !in_array($type, ['category', 'fabric', 'occasion', 'saree'], true) || $value === '' || mb_strlen($value) > 100
                || ($type === 'saree' && (!is_int($colour) || $colour < 1))) {
                continue;
            }
            $tiles[] = ['name' => $name, 'image' => $img, 'type' => $type, 'value' => $value] + ($type === 'saree' ? ['colour' => $colour] : []);
        }
        return ['active' => ($body['active'] ?? false) === true, 'title' => $title !== '' && mb_strlen($title) <= 80 ? $title : 'Shop Our Sarees', 'tiles' => $tiles];
    }

    /** v54f: GET api/catalog_home_sections.php (same key): custom home sections. Bad sections, items or SKUs are left out. @return list<array{title:string,subtitle:string,total:int,items:list<array{sku:string,colour:int}>}> */
    public function homeSections(?float $deadline = null): array
    {
        $body = $this->expectOk($this->call('GET', 'api/catalog_home_sections.php', [], null, $deadline), 'home sections');
        $out = [];
        foreach (is_array($body['sections'] ?? null) ? $body['sections'] : [] as $s) {
            $title = is_array($s) && is_string($s['title'] ?? null) ? trim($s['title']) : '';
            $items = [];
            foreach (is_array($s['items'] ?? null) ? $s['items'] : [] as $i) {
                if (is_array($i) && is_string($i['sku'] ?? null) && $i['sku'] !== '' && mb_strlen($i['sku']) <= 60 && is_int($i['colour'] ?? null) && $i['colour'] > 0) {
                    $items[] = ['sku' => $i['sku'], 'colour' => $i['colour']];
                }
            }
            if ($title === '' || mb_strlen($title) > 80 || count($items) < 2) {
                continue;
            }
            $sub = is_string($s['subtitle'] ?? null) ? trim($s['subtitle']) : '';
            $out[] = ['title' => $title, 'subtitle' => mb_strlen($sub) <= 120 ? $sub : '', 'total' => max(count($items), (int) ($s['total'] ?? 0)), 'items' => $items];
        }
        return $out;
    }

    /** p15 B4: GET api/order_track.php (order key): status_label, awb, courier, tracking_url, history. @return array<string,mixed> */
    public function trackOrder(string $orderNo): array
    {
        $body = $this->expectOk($this->call('GET', 'api/order_track.php', ['external_order_id' => $orderNo], null, microtime(true) + 4, $this->orderApiKey ?? ''), 'order status');
        if (!is_array($body['order'] ?? null)) {
            throw new ErpException('the ERP\'s order status answer was not in the agreed format', 'bad-response');
        }
        return $body['order'];
    }

    /** EP4e: GET api/return_status.php (order key): can_request, message, items (ERP item ids), returns. @return array<string,mixed> */
    public function returnStatus(string $orderNo): array
    {
        return $this->expectOk($this->call('GET', 'api/return_status.php', ['order_no' => $orderNo], null, microtime(true) + 4, $this->orderApiKey ?? ''), 'return status');
    }

    /**
     * EP4e: POST api/return_create.php (order key). $phone = the order's own delivery phone (never typed by the customer).
     * @param list<int> $itemIds ERP item ids from returnStatus()
     * @return array{ok:bool,returnNo?:string,status?:string,error?:string} ok=false = the ERP refused by a rule (message is for the customer)
     */
    public function createReturn(string $orderNo, string $phone, array $itemIds, string $reason, string $note): array
    {
        if ($this->orderApiKey === null || $this->orderApiKey === '') {
            throw new ErpNotConfiguredException('order key');
        }
        $reply = $this->call('POST', 'api/return_create.php', [], ['order_no' => $orderNo, 'phone' => $phone, 'item_ids' => $itemIds, 'reason' => $reason, 'note' => $note], microtime(true) + 8, $this->orderApiKey);
        $this->logger?->channel('erp')->info('erp return call', ['orderNo' => $orderNo, 'status' => $reply['status']]); // never the phone
        $body = is_array($reply['body']) ? $reply['body'] : [];
        if ($reply['status'] === 201 && ($body['ok'] ?? null) === true) {
            return ['ok' => true, 'returnNo' => (string) ($body['return_no'] ?? ''), 'status' => (string) ($body['status'] ?? '')];
        }
        if (($reply['status'] === 409 || $reply['status'] === 422) && is_string($body['error'] ?? null)) {
            return ['ok' => false, 'error' => $body['error']];
        }
        throw new ErpException('the ERP did not save the return (HTTP ' . $reply['status'] . ')', $reply['status'] === 401 || $reply['status'] === 403 ? 'auth' : 'bad-response');
    }

    /** B2 (p9): the ERP's live coupons (api/coupons.php, order key). @return list<array<string,mixed>> */
    public function listCoupons(?float $deadline = null): array
    {
        $body = $this->expectOk($this->call('GET', 'api/coupons.php', [], null, $deadline, $this->orderApiKey ?? ''), 'coupon list');
        return array_values(array_filter(is_array($body['coupons'] ?? null) ? $body['coupons'] : [], static fn ($c): bool => is_array($c) && is_string($c['title'] ?? null)));
    }

    /** B2 (p9): the ERP's quote for a cart. @return array{ok:bool, discountPaise?:int, code?:string, reason?:string} */
    public function quoteCoupon(string $code, array $items, string $mobile, string $email): array
    {
        $items = array_map(static fn (array $i): array => ['sku' => \Pratyangi\Catalog\Colours::split($i['sku'])[0], 'quantity' => $i['quantity']], $items);
        $reply = $this->call('POST', 'api/coupons.php', [], ['code' => $code, 'items' => $items, 'customer_mobile' => $mobile, 'customer_email' => $email], microtime(true) + 8, $this->orderApiKey ?? '');
        $body = $reply['status'] === 200 && is_array($reply['body']) && ($reply['body']['ok'] ?? null) === false ? $reply['body'] : $this->expectOk($reply, 'coupon quote'); // ok:false = a rule said no (reason)
        if (($body['ok'] ?? null) === true && is_string($body['discount'] ?? null)) {
            return ['ok' => true, 'discountPaise' => (int) Money::parseRupees($body['discount']), 'code' => (string) ($body['code'] ?? $code)];
        }
        return ['ok' => false, 'reason' => is_string($body['reason'] ?? null) ? $body['reason'] : 'This coupon code is not valid.'];
    }

    public function getAvailability(array $skus, ?float $deadline = null): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($skus)), self::STOCK_BATCH) as $batch) {
            $payload = ['skus' => $batch] + ($this->warehouse !== null && $this->warehouse !== '' ? ['warehouse' => $this->warehouse] : []);
            $body = $this->expectOk($this->call('POST', 'api/catalog_stock.php', [], $payload, $deadline), 'stock');
            $rows = $body['stock'] ?? null;
            if (!is_array($rows)) {
                throw new ErpException('the ERP\'s stock answer was not in the agreed format', 'bad-response');
            }
            $asked = array_flip($batch);
            foreach ($rows as $row) {
                $pieces = is_array($row) ? ($row['available_pieces'] ?? null) : null;
                if (is_float($pieces) && $pieces >= 0 && $pieces == floor($pieces) && $pieces < 9007199254740992.0) {
                    $pieces = (int) $pieces;
                }
                if (!is_array($row) || !isset($row['sku']) || !is_string($row['sku']) || $row['sku'] === '' || !is_int($pieces) || $pieces < 0) {
                    throw new ErpException('the ERP\'s stock answer was not in the agreed format', 'bad-response');
                }
                // only SKUs we asked about are accepted; anything else the ERP volunteers is ignored
                if (isset($asked[$row['sku']])) {
                    $out[$row['sku']] = $pieces;
                    // SF1 (ERP CAT3): per-colour online pieces under the line key "SKU@colourId"
                    foreach (is_array($row['colours'] ?? null) ? $row['colours'] : [] as $c) {
                        if (is_array($c) && is_int($c['colour_id'] ?? null) && $c['colour_id'] > 0 && is_int($c['available'] ?? null) && $c['available'] >= 0) {
                            $out[\Pratyangi\Catalog\Colours::key($row['sku'], $c['colour_id'])] = $c['available'];
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * ERP1: api/order_cancel.php (order key). Releases the ERP's reserved stock for a storefront order that is cancelled or refunded before dispatch.
     * Safe to repeat: an order already cancelled answers "already". @return string cancelled | already | dispatched (409: too late, use returns)
     * @throws ErpNotConfiguredException without an order key, ErpException when the ERP refuses or cannot be reached (the caller retries or a person checks)
     */
    public function cancelOrder(string $orderNo, bool $refunded): string
    {
        if ($this->orderApiKey === null || $this->orderApiKey === '') {
            throw new ErpNotConfiguredException('order key');
        }
        $reply = $this->call('POST', 'api/order_cancel.php', [], ['external_order_id' => $orderNo, 'refunded' => $refunded], null, $this->orderApiKey);
        $this->logger?->channel('erp')->info('erp cancel call', ['orderNo' => $orderNo, 'status' => $reply['status']]);
        $body = is_array($reply['body']) ? $reply['body'] : [];
        if ($reply['status'] === 200 && ($body['ok'] ?? null) === true) {
            return ($body['already'] ?? false) === true ? 'already' : 'cancelled';
        }
        if ($reply['status'] === 409) {
            return 'dispatched';
        }
        if ($reply['status'] === 404 && ($body['error'] ?? null) === 'Order not found') {
            return 'unknown'; // COD-1: the ERP never saved this order: nothing to release
        }
        throw new ErpException('the ERP did not cancel the order (HTTP ' . $reply['status'] . ')', $reply['status'] === 401 || $reply['status'] === 403 ? 'auth' : 'bad-response');
    }

    /** SF3: the order total the ERP says it booked ("order_amount" or "total_amount", rupees), or null when it does not say. */
    private static function totalOf(array $row): ?int
    {
        foreach (['order_amount', 'total_amount'] as $k) {
            if (is_string($row[$k] ?? null) || is_int($row[$k] ?? null) || is_float($row[$k] ?? null)) {
                return Money::parseRupees((string) $row[$k]);
            }
        }
        return null;
    }

    public function createOrder(array $order): array
    {
        // the website's own mistakes: fail before anything is sent
        if (preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $order['orderNo']) !== 1 || $order['orderAmountPaise'] < 0 || $order['items'] === [] || count($order['items']) > 50) {
            throw new ErpOrderRejectedException('the order is not valid', 'invalid');
        }
        $payload = [
            'source' => 'WEBSITE',
            // the order number doubles as the ERP's external id, so a repeated request returns the same order
            'order_no' => $order['orderNo'],
            'external_order_id' => $order['orderNo'],
            'customer_name' => $order['customerName'],
            'customer_mobile' => $order['customerMobile'],
            'shipping_address' => $order['shippingAddress'],
            'items' => array_map(static function (array $i): array {
                [$sku, $colourId] = \Pratyangi\Catalog\Colours::split($i['sku']); // SF1: "SKU@12" -> sku + colour_id; a plain SKU as before
                return ['sku' => $sku, 'quantity' => $i['quantity']] + ($colourId !== null ? ['colour_id' => $colourId] : []);
            }, $order['items']),
            'order_amount' => Money::toRupeeString($order['orderAmountPaise']),
            'shipping_amount' => Money::toRupeeString((int) ($order['shippingPaise'] ?? 0)), // p12 B5
            'payment_status' => $order['paymentStatus'],
            'notes' => 'Website order',
            'is_gift' => ($order['isGift'] ?? false) ? 1 : 0,
            'coupon_code' => (string) ($order['couponCode'] ?? ''), // B2 (p9): the ERP re-checks the coupon and applies its discount / gift
            'order_env' => $this->orderEnv, // EP3q: LIVE or STAGING (the ERP shows STAGING orders as TEST and never dispatches them)
            'customer_email' => (string) ($order['customerEmail'] ?? ''), // SF19-7: a scalar; the ERP ignores keys it does not know (order_create.php)
        ] + (($order['paymentMethod'] ?? '') === 'COD' ? ['payment_method' => 'COD', 'cod_fee' => Money::toRupeeString((int) ($order['codFeePaise'] ?? 0))] : []) + ($this->warehouse !== null && $this->warehouse !== '' ? ['warehouse' => $this->warehouse] : []);
        if ($this->orderApiKey === null || $this->orderApiKey === '') {
            throw new ErpNotConfiguredException('order key'); // ERP_ORDER_KEY is missing: nothing is sent, and it is never shown as "sold out"
        }
        // from here on any failure may have happened after the ERP saved the order: an ErpException means "outcome unknown"
        $reply = $this->call('POST', 'api/order_create.php', [], $payload, null, $this->orderApiKey);
        $status = $reply['status'];
        $body = $reply['body'];
        $this->logger?->channel('erp')->info('erp order call', ['status' => $status, 'duration_ms' => (int) ($reply['duration'] ?? 0)]);
        if ($status === 201 && is_array($body) && ($body['ok'] ?? null) === true && is_int($body['order_id'] ?? null) && is_string($body['order_no'] ?? null)) {
            return ['erpOrderId' => $body['order_id'], 'erpOrderNo' => $body['order_no'], 'status' => (string) ($body['status'] ?? ''), 'duplicate' => false, 'totalPaise' => self::totalOf($body)];
        }
        $existing = is_array($body) ? ($body['order'] ?? null) : null;
        if ($status === 200 && ($body['ok'] ?? null) === true && ($body['duplicate'] ?? null) === true && is_array($existing) && is_int($existing['id'] ?? null) && is_string($existing['order_no'] ?? null)) {
            return ['erpOrderId' => $existing['id'], 'erpOrderNo' => $existing['order_no'], 'status' => (string) ($existing['status'] ?? ''), 'duplicate' => true, 'totalPaise' => self::totalOf($existing)];
        }
        if ($status === 409 && is_array($body) && ($body['code'] ?? null) === 'COUPON_REJECTED') {
            throw new ErpOrderRejectedException('the ERP refused the coupon', 'coupon-rejected'); // B2 (p9): final, refund path
        }
        if ($status === 409 && is_array($body) && in_array($body['code'] ?? null, ['COD_DISABLED', 'COD_FEE_CHANGED', 'COD_OVER_MAX'], true)) {
            throw new ErpOrderRejectedException('the ERP refused cash on delivery', 'cod-refused'); // COD-1: final, nothing saved there
        }
        if ($status === 409 && is_array($body) && ($body['code'] ?? null) === 'COLOUR_SOLD_OUT') {
            // SF1: the colour has too few pieces: the whole order was refused, nothing reserved (final, like out of stock)
            throw new ErpOrderRejectedException('a colour is sold out', 'out-of-stock', preg_match('/COLOUR_SOLD_OUT:\s*(\S+)/', (string) ($body['error'] ?? ''), $m) === 1 ? [$m[1]] : []);
        }
        if ($status === 422 || $status === 400) {
            // the ERP's wording only picks the kind; it never reaches a customer
            $text = is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : '';
            if (preg_match('/insufficient sellable stock/i', $text) === 1) {
                throw new ErpOrderRejectedException('the ERP does not have enough stock', 'out-of-stock', preg_match('/stock for (.+?) · /iu', $text, $m) === 1 ? [$m[1]] : []);
            }
            if (preg_match('/unknown sku/i', $text) === 1) {
                throw new ErpOrderRejectedException('the ERP does not know a SKU', 'unknown-sku', preg_match('/unknown sku:\s*(.+)$/i', $text, $m) === 1 ? [trim($m[1])] : []);
            }
            if (preg_match('#product is missing/inactive#i', $text) === 1) {
                throw new ErpOrderRejectedException('a product is missing or inactive', 'product-unavailable');
            }
            if (preg_match('/reserved by another order/i', $text) === 1) {
                throw new ErpOrderRejectedException('a garment was reserved by another order', 'retryable');
            }
            if (preg_match('/multiple fulfilment warehouses|unknown or disabled fulfilment/i', $text) === 1) {
                throw new ErpOrderRejectedException('the ERP fulfilment location is not set up', 'config');
            }
            // the ERP says 422 means out of stock or an unknown SKU, whatever the wording: final. A 400 is our own bad request: not final.
            throw new ErpOrderRejectedException('the ERP refused the order', $status === 422 ? 'unprocessable' : 'rejected');
        }
        // key refused, licence off, 429/5xx, a redirect or an answer we cannot read: the outcome is unknown
        $kind = $status === 401 || $status === 403 ? 'auth' : ($status === 402 || $status === 503 ? 'disabled' : ($status === 429 || $status >= 500 ? 'unavailable' : 'bad-response'));
        throw new ErpException('the ERP answered the order with HTTP ' . $status, $kind);
    }

    /**
     * @param array<string,scalar> $query
     * @param array<mixed>|null $json
     * @return array{status:int,body:mixed}
     */
    private function call(string $method, string $path, array $query, ?array $json, ?float $deadline, ?string $key = null): array
    {
        $timeoutMs = $this->timeoutMs;
        if ($deadline !== null) {
            $left = (int) floor(($deadline - microtime(true)) * 1000);
            if ($left <= 0) {
                throw new ErpException('the ERP did not answer in time', 'timeout');
            }
            $timeoutMs = min($timeoutMs, $left);
        }
        $url = $this->baseUrl . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . ($key ?? $this->apiKey), 'Expect:'];
        $buffer = '';
        $size = 0;
        $tooBig = false;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ErpException('the ERP request could not be prepared', 'unreachable');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$buffer, &$size, &$tooBig): int {
                $size += strlen($data);
                if ($size > self::MAX_BODY_BYTES) {
                    $tooBig = true;
                    return 0; // abort the transfer
                }
                $buffer .= $data;
                return strlen($data);
            },
        ];
        if ($this->caBundle !== null && $this->caBundle !== '') {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $started = microtime(true);
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        if ($ok === false) {
            $kind = $tooBig ? 'bad-response' : ($errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'unreachable');
            $this->logger?->channel('erp')->warn('erp call failed', ['provider' => 'erp', 'endpoint' => $path, 'reason' => $kind,
                'status' => $status,
                'status_code' => $status,
                'duration' => $durationMs,
                'duration_ms' => $durationMs,
                'failure' => $kind,
                'failure_kind' => $kind,
            ]);
            if ($tooBig) {
                throw new ErpException('the ERP\'s answer was too large', 'bad-response');
            }
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new ErpException('the ERP did not answer within ' . $timeoutMs . ' ms', 'timeout');
            }
            throw new ErpException('the ERP could not be reached', 'unreachable');
        }
        $body = null;
        if (trim($buffer) !== '') {
            $decoded = json_decode($buffer, true, 64, JSON_BIGINT_AS_STRING);
            $body = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        return ['status' => $status, 'body' => $body, 'duration' => $durationMs];
    }

    /**
     * Turns the HTTP status into the right failure and returns the decoded {"ok":true,...} body.
     * @param array{status:int,body:mixed,duration?:int} $reply
     * @return array<string,mixed>
     */
    private function expectOk(array $reply, string $what): array
    {
        $status = $reply['status'];
        $durationMs = (int) ($reply['duration'] ?? 0);
        $kind = null;
        $exc = null;
        if ($status === 401 || $status === 403) {
            $kind = 'auth';
            $exc = new ErpException('the ERP refused the API key', 'auth');
        } elseif ($status === 503) {
            $kind = 'disabled';
            $exc = new ErpException('the ERP\'s API is switched off (no key configured on the ERP side)', 'disabled');
        } elseif ($status === 402) {
            $kind = 'disabled';
            $exc = new ErpException('the ERP refused the request because its licence is not active', 'disabled');
        } elseif ($status === 429 || $status >= 500) {
            $kind = 'unavailable';
            $exc = new ErpException('the ERP failed (HTTP ' . $status . ')', 'unavailable');
        } elseif ($status >= 300 && $status < 400) {
            $kind = 'unreachable';
            $exc = new ErpException('the ERP tried to redirect, which is refused', 'unreachable');
        } elseif ($status !== 200) {
            $kind = 'bad-response';
            $exc = new ErpException('the ERP answered the ' . $what . ' request with HTTP ' . $status, 'bad-response');
        } else {
            $body = $reply['body'];
            if (!is_array($body) || ($body['ok'] ?? null) !== true) {
                $kind = 'bad-response';
                $exc = new ErpException('the ERP\'s ' . $what . ' answer was not in the agreed format', 'bad-response');
            }
        }
        if ($exc !== null) {
            $this->logger?->channel('erp')->warn('erp call failed', ['provider' => 'erp', 'endpoint' => $what, 'reason' => $exc->getMessage(),
                'status' => $status,
                'status_code' => $status,
                'duration' => $durationMs,
                'duration_ms' => $durationMs,
                'failure' => $kind,
                'failure_kind' => $kind,
            ]);
            throw $exc;
        }
        $this->logger?->channel('erp')->info('erp call ok', [
            'status' => $status,
            'status_code' => $status,
            'duration' => $durationMs,
            'duration_ms' => $durationMs,
            'failure' => null,
            'failure_kind' => null,
        ]);
        return $reply['body'];
    }
}
