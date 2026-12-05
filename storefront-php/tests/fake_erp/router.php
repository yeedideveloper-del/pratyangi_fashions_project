<?php
declare(strict_types=1);

// Router script for `php -S 127.0.0.1:<port> tests/fake_erp/router.php`. A fake ERP for tests ONLY (no real data, no real key).
// State lives in the folder named by the environment variable PF_FAKE_ERP_DIR:
//   fail.flag      -> every API call answers 500
//   cursor.flag    -> the first page answers a cursor that does not advance
//   redirect.flag  -> products answer a 302
//   big.flag       -> products answer a body larger than the client's cap
//   requests.log   -> one JSON line per request: method, path, query, bearer ok?, body
const FAKE_KEY = 'fake-erp-key-0123456789abcdef0123456789';
const FAKE_ORDER_KEY = 'fake-erp-order-key-0123456789abcdef01'; // opens api/order_create.php only; the catalogue key does not, and this one does not open the catalogue

$dir = getenv('PF_FAKE_ERP_DIR') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = file_get_contents('php://input') ?: '';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$authOk = $auth === 'Bearer ' . FAKE_KEY;
$orderAuthOk = $auth === 'Bearer ' . FAKE_ORDER_KEY;
file_put_contents($dir . '/requests.log', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $path,
    'query' => $_SERVER['QUERY_STRING'] ?? '',
    'authOk' => $authOk,
    'orderAuthOk' => $orderAuthOk,
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
    'body' => $body,
]) . "\n", FILE_APPEND);

$reply = static function (int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
};
$row = static fn (string $sku, string $name, array $over = []): array => $over + [
    'sku' => $sku, 'name' => $name, 'category' => 'Sarees', 'fabric' => 'Silk', 'pattern_name' => null, 'design_model' => null,
    'color' => 'Red', 'size' => null, 'mrp' => '2000.00', 'retail_price' => '1500.00', 'offer_price' => '1299.50', 'tax_rate' => '5.00', 'image_path' => null,
];

// B2 (p9): coupons.json = {"coupons":[...], "quotes":{"CODE":{"discount":"10.00"}|{"reason":"..."}}} (missing = no coupons); coupon_reject.flag -> order_create 409 COUPON_REJECTED
if ($path === '/api/coupons.php') {
    if (!$orderAuthOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    $cfg = is_file($dir . '/coupons.json') ? (json_decode((string) file_get_contents($dir . '/coupons.json'), true) ?: []) : [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        $reply(200, ['ok' => true, 'coupons' => $cfg['coupons'] ?? []]);
        return;
    }
    $code = strtoupper((string) ((json_decode($body, true) ?: [])['code'] ?? ''));
    $q = $cfg['quotes'][$code] ?? ['reason' => 'This coupon code is not valid.'];
    $reply(200, isset($q['discount']) ? ['ok' => true, 'code' => $code, 'discount' => $q['discount'], 'giftSku' => null] : ['ok' => false, 'reason' => $q['reason']]);
    return;
}

// p25: api/catalog_shop_sarees.php = sarees.json (missing = section off); fail.flag = 500
if ($path === '/api/catalog_shop_sarees.php') {
    if (!$authOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    if (is_file($dir . '/fail.flag')) {
        $reply(500, ['ok' => false, 'error' => 'boom']);
        return;
    }
    $reply(200, is_file($dir . '/sarees.json') ? json_decode((string) file_get_contents($dir . '/sarees.json'), true) : ['ok' => true, 'active' => false, 'title' => 'Shop Our Sarees', 'tiles' => []]);
    return;
}
// v54f: api/catalog_home_sections.php = home_sections.json (missing = no sections); fail.flag = 500
if ($path === '/api/catalog_home_sections.php') {
    if (!$authOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    if (is_file($dir . '/fail.flag')) {
        $reply(500, ['ok' => false, 'error' => 'boom']);
        return;
    }
    $reply(200, is_file($dir . '/home_sections.json') ? json_decode((string) file_get_contents($dir . '/home_sections.json'), true) : ['ok' => true, 'sections' => []]);
    return;
}
if ($path === '/api/catalog_products.php' || $path === '/api/catalog_stock.php') {
    if (is_file($dir . '/fail.flag')) {
        $reply(500, ['ok' => false, 'error' => 'boom']);
        return;
    }
    if (!$authOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
}

if ($path === '/api/catalog_products.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (is_file($dir . '/redirect.flag')) {
        header('Location: http://127.0.0.1:1/elsewhere', true, 302);
        return;
    }
    if (is_file($dir . '/big.flag')) {
        header('Content-Type: application/json');
        echo '{"ok":true,"products":[],"pad":"' . str_repeat('x', 8100000) . '","next_cursor":null}';
        return;
    }
    $after = (int) ($_GET['after_id'] ?? 0);
    if ($after === 0) {
        $reply(200, ['ok' => true, 'products' => [
            $row('FAKE-1', 'First Saree', ['online_title' => is_file($dir . '/renamed.flag') ? 'Zari Border Crimson Red Fancy Art Silk Saree' : 'Old Online Title']), // P7: renamed.flag = the ERP online title changed
            $row('FAKE-2', 'Second Saree', ['offer_price' => null, 'retail_price' => '999.00', 'wholesale_price' => '1.00']),
            $row('FAKE-BAD', 'Bad price', ['retail_price' => 'ten', 'offer_price' => null]),
        ], 'next_cursor' => is_file($dir . '/cursor.flag') ? '0' : '3']);
        return;
    }
    $reply(200, ['ok' => true, 'products' => [
        $row('FAKE-4', 'Fourth Saree'),
        $row('FAKE-1', 'Duplicate of first'),
    ], 'next_cursor' => null]);
    return;
}

if ($path === '/api/catalog_stock.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $data = json_decode($body, true);
    $skus = is_array($data['skus'] ?? null) ? $data['skus'] : [];
    $stock = [];
    foreach ($skus as $i => $sku) {
        $stock[] = ['sku' => $sku, 'available_pieces' => is_file($dir . '/stock_ok.flag') ? 50 : $i % 3];
    }
    $stock[] = ['sku' => 'NOT-ASKED', 'available_pieces' => 99];
    $reply(200, ['ok' => true, 'stock' => $stock]);
    return;
}

if ($path === '/api/order_track.php') { // p16: answers track.json from the state folder (written by the test); none = 404
    $reply($orderAuthOk ? (is_file($dir . '/track.json') ? 200 : 404) : 401, $orderAuthOk && is_file($dir . '/track.json') ? ['ok' => true, 'order' => json_decode((string) file_get_contents($dir . '/track.json'), true)] : ['ok' => false]);
    return;
}

if ($path === '/api/return_status.php' || $path === '/api/return_create.php') { // EP4e: answers <name>.json {"status":n,"body":{...}} written by the test
    $f = $dir . '/' . basename($path, '.php') . '.json';
    $a = $orderAuthOk && is_file($f) ? json_decode((string) file_get_contents($f), true) : ['status' => $orderAuthOk ? 404 : 401, 'body' => ['ok' => false]];
    $reply((int) $a['status'], $a['body']);
    return;
}

// COD-1: api/shipping_rates.php = rates.json (the ERP's JSON incl. "cod"); missing = 404 (the shop uses its defaults, COD off)
if ($path === '/api/shipping_rates.php') {
    if (!$authOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    is_file($dir . '/fail.flag') ? $reply(500, ['ok' => false, 'error' => 'boom']) : (is_file($dir . '/rates.json') ? $reply(200, ['ok' => true] + (json_decode((string) file_get_contents($dir . '/rates.json'), true) ?: [])) : $reply(404, ['ok' => false, 'error' => 'not here']));
    return;
}

if ($path === '/api/order_cancel.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_file($dir . '/cancel_unknown.flag')) {
    file_put_contents($dir . '/cancels.log', (string) ((json_decode((string) file_get_contents('php://input'), true) ?: [])['external_order_id'] ?? '') . "\n", FILE_APPEND);
    $reply(404, ['ok' => false, 'error' => 'Order not found']); // COD-1: the ERP never saved this order
    return;
}

if ($path === '/api/order_create.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_file($dir . '/cod_refuse.flag') && ((json_decode($body, true) ?: [])['payment_method'] ?? '') === 'COD') {
    $reply(409, ['ok' => false, 'code' => 'COD_DISABLED', 'error' => 'Cash on delivery is off.']); // COD-1
    return;
}

if ($path === '/api/order_cancel.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // ERP1: first cancel of an order = cancelled, then already; cancel_409.flag = dispatched; every call is counted in cancels.log
    if (!$orderAuthOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $no = (string) ($in['external_order_id'] ?? '');
    $log = $dir . '/cancels.log';
    $seen = is_file($log) && in_array($no, file($log, FILE_IGNORE_NEW_LINES) ?: [], true);
    file_put_contents($log, $no . "\n", FILE_APPEND);
    if (is_file($dir . '/cancel_down.flag')) { // p28: the ERP is down (every call counted above)
        $reply(500, ['ok' => false, 'error' => 'boom']);
        return;
    }
    if (is_file($dir . '/cancel_409.flag')) {
        $reply(409, ['ok' => false, 'error' => 'Order already dispatched']);
        return;
    }
    $reply(200, ['ok' => true, 'already' => $seen, 'order_no' => 'ERP-' . $no, 'status' => 'CANCELLED']);
    return;
}

if ($path === '/api/order_create.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // order_503.flag -> 503 (the ERP says its order API is switched off), order_422.flag -> 422 with wording we do not know (still final), order_oos.flag -> 422 stock refusal, order_unknown.flag -> 422 unknown sku, order_config.flag -> 422 fulfilment setup,
    // order_down.flag -> 500, order_slow.flag -> the order IS saved but the answer comes after 2 s (the client times out first: answer lost),
    // stock_ok.flag -> the stock call answers 50 for every SKU (so the early stock check passes)
    if (!$orderAuthOk) {
        $reply(401, ['ok' => false, 'error' => 'bad key']);
        return;
    }
    if (is_file($dir . '/order_503.flag')) {
        $reply(503, ['ok' => false, 'error' => 'order API is switched off']);
        return;
    }
    if (is_file($dir . '/order_down.flag')) {
        $reply(500, ['ok' => false, 'error' => 'boom']);
        return;
    }
    $data = json_decode($body, true) ?: [];
    $store = $dir . '/orders.json';
    $known = is_file($store) ? (json_decode((string) file_get_contents($store), true) ?: []) : [];
    $no = (string) ($data['order_no'] ?? '');
    // the ERP team: ALWAYS both ids, and payment_status PAID or COD
    if ($no === '' || (string) ($data['external_order_id'] ?? '') === '' || !in_array($data['payment_status'] ?? null, ['PAID', 'COD'], true)) {
        $reply(400, ['ok' => false, 'error' => 'order_no, external_order_id and a payment_status of PAID or COD are required']);
        return;
    }
    if (is_file($dir . '/coupon_reject.flag') && ($data['coupon_code'] ?? '') !== '') {
        $reply(409, ['ok' => false, 'code' => 'COUPON_REJECTED', 'error' => 'This offer is for your first order only.']);
        return;
    }
    if (is_file($dir . '/order_422.flag')) {
        $reply(422, ['ok' => false, 'error' => 'cannot process this order']);
        return;
    }
    if (is_file($dir . '/order_oos.flag')) {
        $reply(422, ['ok' => false, 'error' => 'insufficient sellable stock for FAKE-1 · need 1']);
        return;
    }
    if (is_file($dir . '/order_colour.flag')) { // SF4b: the ERP's colour-level sold out
        $reply(409, ['ok' => false, 'code' => 'COLOUR_SOLD_OUT', 'error' => 'COLOUR_SOLD_OUT: FAKE-1@1']);
        return;
    }
    if (is_file($dir . '/order_unknown.flag')) {
        $reply(422, ['ok' => false, 'error' => 'unknown sku: FAKE-1']);
        return;
    }
    if (is_file($dir . '/order_config.flag')) {
        $reply(422, ['ok' => false, 'error' => 'multiple fulfilment warehouses']);
        return;
    }
    if (isset($known[$no])) {
        $reply(200, ['ok' => true, 'duplicate' => true, 'order' => ['id' => $known[$no], 'order_no' => $no, 'status' => 'ALLOCATED']]);
        return;
    }
    $known[$no] = count($known) + 100;
    file_put_contents($store, json_encode($known));
    if (is_file($dir . '/order_slow.flag')) {
        sleep(2);
    }
    // SF4: amount_echo.flag -> the reply carries order_amount = what was sent (like ERP CAT4); amount_off.flag -> 1.00 less (a mismatch)
    $amount = is_file($dir . '/amount_off.flag') ? ['order_amount' => number_format((float) ($data['order_amount'] ?? 0) - 1, 2, '.', '')] : (is_file($dir . '/amount_echo.flag') ? ['order_amount' => (string) ($data['order_amount'] ?? '')] : []);
    $reply(201, ['ok' => true, 'order_id' => $known[$no], 'order_no' => $no, 'status' => 'ALLOCATED'] + $amount);
    return;
}

$reply(404, ['ok' => false, 'error' => 'no such endpoint']);
