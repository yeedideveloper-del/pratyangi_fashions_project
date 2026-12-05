<?php
declare(strict_types=1);

// v54: delivery zone per pincode, the zone charge, the ERP rates cache, the date (Sundays skipped), Shiprocket's zone, and the Pay check.
// No database, fake courier. Run: php tests/shipping_zones_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/FakeShiprocket.php';

use Pratyangi\Shipping\PincodeCheck;
use Pratyangi\Shipping\Rates;
use Pratyangi\Shipping\ShiprocketHttpClient;
use Pratyangi\Shipping\Zones;

$t = new TestCase('shipping_zones_test');
$R = Zones::DEFAULT_RATES;

$t->test('each zone: 1 saree = first, 3 sarees = first + 2 x extra (defaults A 90/50 B 90/60 C 100/65 D 110/70 E 140/100)', function () use ($t, $R): void {
    foreach (['A' => [9000, 19000], 'B' => [9000, 21000], 'C' => [10000, 23000], 'D' => [11000, 25000], 'E' => [14000, 34000]] as $z => [$one, $three]) {
        $t->same([$one, $three], [Zones::chargePaise($R, $z, 1, 150000), Zones::chargePaise($R, $z, 3, 150000)], "zone $z");
    }
});
$t->test('free at or above Rs2000 (after coupon); unknown zone = fallback Rs110; empty bag = 0', function () use ($t, $R): void {
    $t->same(0, Zones::chargePaise($R, 'E', 3, 200000), 'exactly 2000 = free');
    $t->same(14000, Zones::chargePaise($R, 'E', 1, 199999), 'one paisa below = charged');
    $t->same([11000, 11000], [Zones::chargePaise($R, null, 1, 1000), Zones::chargePaise($R, 'Z', 3, 1000)], 'fallback, no extra');
    $t->same(0, Zones::chargePaise($R, 'A', 0, 0));
});
$t->test('map fallback: 500xxx A, rest of Telangana B, metros C, NE / J&K / islands E, rest D', function () use ($t): void {
    $cases = ['500072' => 'A', '500081' => 'A', '501101' => 'B', '506001' => 'B', '509001' => 'B', '110001' => 'C', '400001' => 'C', '600001' => 'C', '700001' => 'C', '560001' => 'C',
        '781001' => 'E', '795001' => 'E', '180001' => 'E', '190001' => 'E', '744101' => 'E', '520001' => 'D', '302001' => 'D', '411001' => 'D', '743001' => 'D'];
    foreach ($cases as $pin => $z) {
        $t->same($z, Zones::fromPincode((string) $pin), (string) $pin);
    }
    $t->same(['A', 'E', 'C', null, null], [Zones::fromShiprocket('z_a'), Zones::fromShiprocket('Z_E'), Zones::fromShiprocket('c'), Zones::fromShiprocket('z_f'), Zones::fromShiprocket(null)]);
});
$t->test('delivery date: today + days, Sundays skipped (IST)', function () use ($t): void {
    $fri = gmmktime(4, 0, 0, 11, 20, 2026); // Fri 20 Nov 2026 09:30 IST
    $t->same('Sat, 21 Nov', Zones::deliveryDate($fri, 1));
    $t->same('Mon, 23 Nov', Zones::deliveryDate($fri, 2), 'Sunday 22 skipped');
    $t->same('Fri, 27 Nov', Zones::deliveryDate($fri, 6));
    $sat = gmmktime(20, 0, 0, 11, 21, 2026); // Sun 22 Nov 01:30 IST
    $t->same('Mon, 23 Nov', Zones::deliveryDate($sat, 1), 'from a Sunday: Monday');
});
$t->test('Shiprocket answer: zone, each courier rate and days are read', function () use ($t): void {
    $r = ShiprocketHttpClient::parseServiceability(200, ['data' => ['available_courier_companies' => [
        ['courier_name' => 'Xpress', 'rate' => 64.5, 'estimated_delivery_days' => '4', 'zone' => 'z_d', 'city' => 'Jaipur', 'state' => 'Rajasthan'],
        ['courier_name' => 'Blue', 'rate' => '91', 'estimated_delivery_days' => 3, 'zone' => 'z_d']]]]);
    $t->same(['D', 3, 'Jaipur'], [$r['zone'], $r['days'], $r['city']]);
    $t->same([['name' => 'Xpress', 'rate' => 64.5, 'days' => 4], ['name' => 'Blue', 'rate' => 91.0, 'days' => 3]], $r['couriers']);
});
$t->test('pincode check: Shiprocket zone wins; none = map; down or slow = map zone + its days, still "unknown"; cached 24 h', function () use ($t): void {
    $fake = new FakeShiprocket();
    $fake->pins['302001'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Jaipur', 'state' => 'Rajasthan', 'days' => 4, 'zone' => 'z_c'];
    $fake->pins['500072'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Hyderabad', 'state' => 'Telangana', 'days' => null];
    $clock = new FixedClock((float) gmmktime(4, 0, 0, 11, 20, 2026));
    $check = new PincodeCheck($fake, Tmp::dir('pf_zone_'), $clock);
    $a = $check->check('302001');
    $t->same(['ok', 'C', 4, 'Jaipur', 'Wed, 25 Nov'], [$a['status'], $a['zone'], $a['days'], $a['city'], $a['eta']], 'Shiprocket zone C, 4 days skipping Sunday');
    $b = $check->check('500072');
    $t->same(['A', 2, 'Mon, 23 Nov'], [$b['zone'], $b['days'], $b['eta']], 'no zone, no days: map A, 2 days');
    $check->check('302001');
    $t->same(2, $fake->calls['serviceability'], 'the second 302001 came from the 24 h cache');
    $fake->down = true; // the HTTP client turns a timeout (over 3 s) into this same exception
    $c = (new PincodeCheck($fake, Tmp::dir('pf_zone_'), $clock))->check('781001');
    $t->same(['unknown', 'E', 7, 'Sat, 28 Nov'], [$c['status'], $c['zone'], $c['days'], $c['eta']], 'down: map E, 7 days');
    $d = (new PincodeCheck(null, Tmp::dir('pf_zone_'), $clock))->check('110001');
    $t->same(['unknown', 'C'], [$d['status'], $d['zone']], 'Shiprocket not set: map');
    $no = (new PincodeCheck(new FakeShiprocket(), Tmp::dir('pf_zone_'), $clock))->check('999999');
    $t->same([null, 'no'], [$no['zone'], $no['status']], 'not serviceable: no zone, no charge');
});
$t->test('v54c parcel: weight per saree x sarees (min 0.5 kg), box from the settings; ERP never answered = 0.5 kg + 22 x 18 x 5', function () use ($t, $R): void {
    $t->same(['weight' => 1.5, 'length' => 22.0, 'breadth' => 18.0, 'height' => 5.0], Zones::parcel($R, 3), '0.5 x 3 = 1.5 kg');
    $t->same(0.5, Zones::parcel(['weightKg' => 0.3] + $R, 1)['weight'], 'at least 0.5 kg');
    $t->same(['weight' => 1.2, 'length' => 40.0, 'breadth' => 30.0, 'height' => 6.0], Zones::parcel(['weightKg' => 0.4, 'box' => [40.0, 30.0, 6.0]] + $R, 3));
    $c = Rates::clean(['zones' => array_fill_keys(['A', 'B', 'C', 'D', 'E'], ['first' => 90, 'extra' => 50]), 'freeAbove' => 2000, 'fallback' => 110, 'fallbackDays' => '5-7 days', 'weightKg' => 0.45, 'box' => ['l' => 36, 'b' => 26, 'h' => 6]]);
    $t->same([0.45, [36.0, 26.0, 6.0]], [$c['weightKg'], $c['box']], 'from the ERP answer');
    $old = Rates::clean(['zones' => array_fill_keys(['A', 'B', 'C', 'D', 'E'], ['first' => 90, 'extra' => 50]), 'freeAbove' => 2000, 'fallback' => 110]);
    $t->same([0.5, [22.0, 18.0, 5.0]], [$old['weightKg'], $old['box']], 'an ERP without the parcel fields');
});
$t->test('v54c Shiprocket gets the weight: serviceability for 3 sarees asks 1.5 kg (own cache entry); order create sends the same weight and box', function () use ($t, $R): void {
    $fake = new FakeShiprocket();
    $fake->pins['302001'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Jaipur', 'state' => 'Rajasthan', 'days' => 4];
    $check = new PincodeCheck($fake, Tmp::dir('pf_w_'), new FixedClock(1795000000.0));
    $check->check('302001', Zones::parcel($R, 3)['weight']);
    $check->check('302001');
    $t->same([1.5, 0.5], $fake->weights, '1.5 kg, then 0.5 kg (one saree) as a separate cache entry');
    $sent = [];
    $tr = static function (string $m, string $p, ?string $b, ?string $tok) use (&$sent): array {
        $sent[] = [$p, $b];
        if ($p === '/auth/login') { return [200, ['token' => 'tok']]; }
        if (str_starts_with($p, '/courier/serviceability')) { return [200, ['data' => ['available_courier_companies' => [['city' => 'J', 'state' => 'R', 'estimated_delivery_days' => 3]]]]]; }
        return [200, ['order_id' => 11, 'shipment_id' => 22]];
    };
    $client = new ShiprocketHttpClient('e@x.test', 'pw', '500081', Tmp::dir('pf_w_') . '/t.json', static fn (): int => 1000, 10, 'http://x', $tr);
    $client->serviceability('302001', 1.5);
    $q = []; parse_str((string) parse_url($sent[1][0], PHP_URL_QUERY), $q);
    $t->same(['1.5', '500081'], [$q['weight'] ?? null, $q['pickup_postcode'] ?? null], 'serviceability query');
    try {
        $client->createShipment(['orderNo' => 'PF1', 'orderDate' => '2026-11-20 10:00', 'pickupName' => 'w', 'name' => 'A', 'address' => 'x', 'city' => 'J', 'pincode' => '302001', 'state' => 'R', 'email' => 'a@x.test', 'phone' => '9876543210',
            'subTotalPaise' => 300000, 'shippingPaise' => 12000, 'items' => [['name' => 'Saree', 'sku' => 'S1', 'units' => 3, 'unitPaise' => 100000, 'hsn' => '5007', 'taxPercent' => 5]]] + Zones::parcel($R, 3));
    } catch (Throwable) {
        // the answer shape does not matter here: only what was sent
    }
    $body = json_decode((string) end($sent)[1], true);
    $t->same([1.5, 22, 18, 5], [$body['weight'] ?? null, $body['length'] ?? null, $body['breadth'] ?? null, $body['height'] ?? null], 'order create body');
    $t->same([3000, 120, '5007', 5], [$body['sub_total'] ?? null, $body['shipping_charges'] ?? null, $body['order_items'][0]['hsn'] ?? null, $body['order_items'][0]['tax'] ?? null], 'v54g: shipping separate, HSN + GST % per item');
    $t->same(5, \Pratyangi\Shipping\Shipments::taxPercent(['unitPricePaise' => 105000, 'quantity' => 1, 'taxPaise' => 5000]), 'v54g: 5% from paise');
});
$t->test('ERP rates: cached 60 s; ERP down = last good copy; never fetched = defaults; a bad answer is ignored', function () use ($t): void {
    $now = 1000; $calls = 0; $erp = ['zones' => ['A' => ['first' => 55, 'extra' => 45], 'B' => ['first' => 60, 'extra' => 60], 'C' => ['first' => 70, 'extra' => 70], 'D' => ['first' => 80, 'extra' => 70], 'E' => ['first' => 110, 'extra' => 100]], 'freeAbove' => 2500, 'fallback' => 90, 'fallbackDays' => '4-6 days'];
    $file = Tmp::dir('pf_rates_') . '/rates.json';
    $mk = static function () use (&$erp, &$calls, $file, &$now): Rates { return new Rates(static function () use (&$erp, &$calls): array { $calls++; if ($erp === null) { throw new RuntimeException('down'); } return $erp; }, $file, static fn (): int => $now); };
    $r = $mk()->get();
    $t->same([[5500, 4500], 250000, 9000, '4-6 days'], [$r['zones']['A'], $r['freeAbovePaise'], $r['fallbackPaise'], $r['fallbackDays']], 'rupees -> paise');
    $now += 59; $mk()->get();
    $t->same(1, $calls, 'within 60 s: no ERP call');
    $now += 2; $erp = null;
    $t->same([5500, 4500], $mk()->get()['zones']['A'], 'ERP down after 60 s: last good copy');
    $t->same(2, $calls);
    $erp = ['zones' => ['A' => ['first' => -5, 'extra' => 1]]];
    $t->same([5500, 4500], $mk()->get()['zones']['A'], 'bad answer ignored');
    $t->same(Zones::DEFAULT_RATES, (new Rates(static fn (): array => throw new RuntimeException('down'), Tmp::dir('pf_rates_') . '/none.json', static fn (): int => 1))->get(), 'never fetched: defaults');
    $t->same(Zones::DEFAULT_RATES, (new Rates(null, Tmp::dir('pf_rates_') . '/none.json', static fn (): int => 1))->get(), 'no ERP: defaults');
});

exit($t->finish());
