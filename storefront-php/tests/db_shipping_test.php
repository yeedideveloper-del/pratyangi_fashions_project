<?php
declare(strict_types=1);

// Throwaway MySQL only (see tests/lib/DbGuard.php). DL2 / p12 against tests/lib/FakeShiprocket.php: a Shiprocket order only for a paid + placed order, exactly one per
// order (repeat calls, a stale claim), failures kept as "failed" and retried while the order stays paid; tracking moves the timeline and sends each
// status's email + SMS exactly once once a waybill is assigned in the panel (a repeated status sends nothing); Shiprocket down changes nothing.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeShiprocket.php';

use Pratyangi\Mail\EventMail;
use Pratyangi\Mail\Mailer;
use Pratyangi\Orders\OrderCard;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Orders\StoredOrder;
use Pratyangi\Shipping\Shipments;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_shipping_test');
$clock = new FixedClock((float) time());
$orders = new OrderRepo($pdo, $clock);
$pdo->prepare('INSERT INTO shop_customers (name, email, email_verified_at, password_hash, created_at, updated_at) VALUES (?, ?, NOW(3), NULL, NOW(3), NOW(3))')->execute(['Asha Rao', 'asha.ship@example.com']);
$cust = (int) $pdo->lastInsertId();

\Pratyangi\Views\ShopInfo::init(Helpers::config(['SHOP_SUPPORT_EMAIL' => 'info@example.test'])); // p12 B8: the staff alert needs a shop address
$mails = [];
$mailer = new class ($mails) implements Mailer {
    public function __construct(private array &$sent) {}
    public function isAvailable(): bool { return true; }
    public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = [$to, $subject]; }
};
$sms = [];
$fake = new FakeShiprocket();
$make = static function () use ($pdo, $orders, $fake, $clock, $mailer, &$sms): Shipments {
    $mail = new EventMail($mailer, EventMail::claimInDb($pdo), EventMail::releaseInDb($pdo), true, $clock);
    return new Shipments($pdo, $orders, $fake, $clock, $mail, EventMail::claimInDb($pdo), static function (string $mobile, string $template, array $vars) use (&$sms): void { $sms[] = [$mobile, $template, $vars]; },
        'warehouse', 'https://shop.example.com');
};
$n = 0;
$newOrder = static function (string $state) use ($orders, $cust, &$n): int {
    $n++;
    $made = $orders->create(['orderNo' => 'PFSHIP' . $n, 'customerId' => $cust, 'key' => 'ship-key-' . str_pad((string) $n, 10, '0'), 'itemsTotalPaise' => 180000, 'taxPaise' => 9000, 'totalPaise' => 189000,
        'shipTo' => ['name' => 'Asha Rao', 'phone' => '9989233328', 'house' => '12-3', 'street' => 'Road No. 2', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
        'items' => [['sku' => 'SAR-1', 'name' => 'Silk Saree', 'quantity' => 2, 'unitPricePaise' => 90000]]]);
    $id = $made['order']->id;
    if ($state !== 'pending') {
        $orders->markPaid($id, 'order_SHIP' . $n . 'ABCDEFGHIJ', 'pay_SHIP' . $n . 'ABCDEFGHIJ', 189000);
    }
    if ($state === 'placed') {
        $orders->markPlaced($id, 9000 + $n, 'confirmed');
    }
    return $id;
};
$assign = static function (int $id) use ($pdo): string { // the courier + waybill assigned by hand in the Shiprocket panel
    $pdo->prepare('UPDATE shop_orders SET awb = ? WHERE id = ?')->execute(['AWB' . $id . '00001', $id]);
    return 'AWB' . $id . '00001';
};
$row = static function (int $id) use ($pdo): array {
    $st = $pdo->prepare('SELECT status, awb, courier, shipment_status, shipment_attempts, shipment_error, sr_order_id, sr_shipment_id FROM shop_orders WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
};

$t->test('create: only a paid AND placed order is booked; an unpaid or still-confirming order is not', function () use ($t, $make, $newOrder, $fake, $row): void {
    $s = $make();
    $pending = $newOrder('pending');
    $confirming = $newOrder('paid');
    $s->create($pending);
    $s->create($confirming);
    $t->same(0, $fake->calls['createShipment'], 'Shiprocket not asked');
    $placed = $newOrder('placed');
    $s->create($placed);
    $r = $row($placed);
    $t->same([StoredOrder::PLACED, null, 'Shiprocket', 'created', 1, '1001', '2001'], [$r['status'], $r['awb'], $r['courier'], $r['shipment_status'], (int) $r['shipment_attempts'], $r['sr_order_id'], $r['sr_shipment_id']]);
    $b = $fake->booked[0];
    $t->same(['PFSHIP3', 'Asha Rao', '9989233328', '500081', 'asha.ship@example.com', 189000, [['name' => 'Silk Saree', 'sku' => 'SAR-1', 'units' => 2, 'unitPaise' => 90000, 'hsn' => null, 'taxPercent' => 5]], 'warehouse'], [$b['orderNo'], $b['name'], $b['phone'], $b['pincode'], $b['email'], $b['subTotalPaise'], $b['items'], $b['pickupName']]);
    $t->same([1.0, 22.0, 18.0, 5.0], [$b['weight'] ?? null, $b['length'] ?? null, $b['breadth'] ?? null, $b['height'] ?? null], 'v54c: 2 sarees x 0.5 kg, box 22 x 18 x 5 (no ERP settings)');
});

$t->test('EP4g: PF-RS28R8SK3XNK numbers: shipping 130 sent, sub_total = goods 718, GST 5 %, sub_total + shipping = total 848', function () use ($t, $make, $orders, $cust, $fake): void {
    $made = $orders->create(['orderNo' => 'PFRS28EXACT', 'customerId' => $cust, 'key' => 'ship-key-rs28exact0', 'itemsTotalPaise' => 71800, 'taxPaise' => 3419, 'totalPaise' => 84800, 'shippingPaise' => 13000,
        'shipTo' => ['name' => 'AP Buyer', 'phone' => '9989233328', 'house' => '4-1', 'street' => 'MG Road', 'city' => 'Vijayawada', 'state' => 'Andhra Pradesh', 'pincode' => '520001'],
        'items' => [['sku' => 'SAR-718', 'name' => 'Cotton Saree', 'quantity' => 1, 'unitPricePaise' => 71800]]]); // no line tax stored, like the live row
    $id = $made['order']->id;
    $orders->markPaid($id, 'order_RS28EXACTABCDEFGHIJ', 'pay_RS28EXACTABCDEFGHIJ', 84800);
    $orders->markPlaced($id, 9900, 'confirmed');
    $make()->create($id);
    $b = end($fake->booked);
    $t->same([71800, 13000, 5], [$b['subTotalPaise'], $b['shippingPaise'], $b['items'][0]['taxPercent']]);
    $t->same(84800, $b['subTotalPaise'] + $b['shippingPaise'], 'reconciles with shop_orders.total_paise');
    $t->same(71800, array_sum(array_map(static fn (array $i): int => $i['unitPaise'] * $i['units'], $b['items'])), 'item prices add up to sub_total (no coupon)');
});
$t->test('idempotent: repeat calls, the retry job and a fresh claim never book a second shipment', function () use ($t, $make, $newOrder, $fake, $row, $clock, $pdo): void {
    $s = $make();
    $id = $newOrder('placed');
    $before = $fake->calls['createShipment'];
    $s->create($id);
    $s->create($id);
    $s->retryPending();
    $t->same($before + 1, $fake->calls['createShipment'], 'one booking');
    $awb = $row($id)['awb'];
    // a request "in flight" (claimed 1 minute ago) is not taken over; only a stale one (over 15 minutes) is
    $other = $newOrder('placed');
    $pdo->prepare("UPDATE shop_orders SET shipment_status = 'creating', shipment_claimed_at = ?, shipment_attempts = 1 WHERE id = ?")->execute([Pratyangi\Support\Clock::sql($clock->now() - 60), $other]);
    $s->create($other);
    $t->same($before + 1, $fake->calls['createShipment'], 'a fresh claim blocks a second request');
    $clock->advance(16 * 60);
    $s->retryPending();
    $t->same('review', $row($other)['shipment_status'], 'a request that never finished goes to review, not a second booking');
    $t->same($before + 1, $fake->calls['createShipment'], 'still one booking');
    $t->same($awb, $row($id)['awb'], 'the first waybill is unchanged');
});

$t->test('failure: logged as failed with a short reason, the order stays paid ("Paid" on the page), the job retries and books it once', function () use ($t, $make, $newOrder, $fake, $row, $orders): void {
    $s = $make();
    $id = $newOrder('placed');
    $fake->down = true;
    $s->create($id);
    $r = $row($id);
    $t->same([StoredOrder::PLACED, null, 'failed', 1, 'Shiprocket did not answer (fake)'], [$r['status'], $r['awb'], $r['shipment_status'], (int) $r['shipment_attempts'], $r['shipment_error']]);
    $t->same('paid', OrderCard::fromStored($orders->findById($id), null)['status'], 'the shopper sees Paid');
    $alerts = static fn (): int => count(array_filter($GLOBALS['mails'], static fn (array $m): bool => str_starts_with($m[1], '[ALERT]')));
    $t->same(1, $alerts(), 'p12 B8: staff alerted');
    $fake->down = false;
    $fake->failCreates = 1;
    $s->retryPending();
    $t->same(['failed', 2], [$row($id)['shipment_status'], (int) $row($id)['shipment_attempts']]);
    $t->same(1, $alerts(), 'one alert per order, not per retry');
    $s->retryPending();
    $r = $row($id);
    $t->same(['created', 3, null], [$r['shipment_status'], (int) $r['shipment_attempts'], $r['shipment_error']]);
    $calls = $fake->calls['createShipment'];
    $s->retryPending();
    $t->same($calls, $fake->calls['createShipment'], 'booked orders are not retried');
});


$t->test('p22b: a paused Shiprocket login does not count as an attempt, the order stays retryable', function () use ($t, $make, $newOrder, $fake, $row): void {
    $s = $make();
    $id = $newOrder('placed');
    $fake->down = true;
    $fake->downMessage = \Pratyangi\Shipping\ShiprocketHttpClient::PAUSED;
    foreach ([1, 2, 3] as $i) { $s->create($id); }
    $r = $row($id);
    $t->same(['failed', 0], [$r['shipment_status'], (int) $r['shipment_attempts']], 'attempts unchanged after 3 paused tries');
    $fake->down = false;
    $s->retryPending();
    $r = $row($id);
    $t->same(['created', 1], [$r['shipment_status'], (int) $r['shipment_attempts']], 'booked once the login works again');
});
$t->test('DL4: a "duplicate order id" refusal = maybe booked: review, never "failed", never retried', function () use ($t, $make, $newOrder, $fake, $row): void {
    $s = $make();
    $id = $newOrder('placed');
    $fake->duplicate = true;
    $s->create($id);
    $fake->duplicate = false;
    $r = $row($id);
    $t->same('review', $r['shipment_status']);
    $t->contains('already exists', (string) $r['shipment_error']);
    $calls = $fake->calls['createShipment'];
    $s->retryPending();
    $s->create($id);
    $t->same($calls, $fake->calls['createShipment'], 'never booked again automatically');
});

$t->test('tracking: each status change = one email (+ one SMS for shipped and delivered); a repeated status sends nothing; the order page follows the courier', function () use ($t, $make, $newOrder, $fake, $row, $orders, $assign, &$mails, &$sms): void {
    $s = $make();
    $id = $newOrder('placed');
    $s->create($id);
    $awb = $assign($id);
$mails = [];
    $sms = [];
    $expect = ['packed' => ['is packed', null], 'shipped' => ['has shipped', 'PF_SHIPPED'], 'out' => ['is out for delivery', null], 'delivered' => ['was delivered', 'PF_DELIVERED']];
    foreach ($expect as $status => [$subject, $template]) {
        $mailsBefore = count($mails);
        $smsBefore = count($sms);
        $fake->status[$awb] = $status;
        $s->poll();
        $s->poll(); // the same status again: nothing new
        $t->same($status, $row($id)['shipment_status'], $status);
        $t->same($mailsBefore + 1, count($mails), $status . ': one email');
        $t->contains($subject, $mails[count($mails) - 1][1], $status . ' subject');
        $t->same('asha.ship@example.com', $mails[count($mails) - 1][0]);
        $t->same($smsBefore + ($template === null ? 0 : 1), count($sms), $status . ': SMS count');
        if ($template !== null) {
            $t->same($template, $sms[count($sms) - 1][1]);
        }
        $t->same($status, OrderCard::fromStored($orders->findById($id), null)['status'], $status . ' on the order page');
    }
    $t->same(['order' => $orders->findById($id)->orderNo, 'courier' => 'Shiprocket', 'awb' => $awb], $sms[0][2], 'PF_SHIPPED values');
    $card = OrderCard::fromStored($orders->findById($id), null);
    $t->same(['Shiprocket', $awb], [$card['courier'], $card['awb']]);
    $fake->status[$awb] = 'packed';
    $count = count($mails);
    $s->poll();
    $t->same(['delivered', $count], [$row($id)['shipment_status'], count($mails)], 'delivered orders are no longer polled; never moves back');
});

$t->test('tracking: returned to sender = one email, no SMS; Shiprocket down = nothing changes; a backwards status is ignored', function () use ($t, $make, $newOrder, $fake, $row, $assign, &$mails, &$sms): void {
    $s = $make();
    $id = $newOrder('placed');
    $s->create($id);
    $awb = $assign($id);
    $fake->status[$awb] = 'shipped';
    $s->poll();
    $fake->status[$awb] = 'packed';
    $m = count($mails);
    $s->poll();
    $t->same(['shipped', $m], [$row($id)['shipment_status'], count($mails)], 'shipped -> packed ignored');
    $fake->down = true;
    $t->same(0, $s->poll());
    $fake->down = false;
    $fake->status[$awb] = 'rto';
    $smsBefore = count($sms);
    $s->poll();
    $s->poll();
    $t->same('rto', $row($id)['shipment_status']);
    $t->same($m + 1, count($mails), 'one RTO email');
    $t->contains('could not be delivered', $mails[count($mails) - 1][1]);
    $t->same($smsBefore, count($sms), 'no RTO SMS (no approved template)');
});

$t->test('SMS off: the status change is logged, not sent, and never sent later either (claimed once)', function () use ($t, $pdo, $orders, $fake, $clock, $mailer, $newOrder, $row, $assign): void {
    $mail = new EventMail($mailer, EventMail::claimInDb($pdo), EventMail::releaseInDb($pdo), true, $clock);
    $off = new Shipments($pdo, $orders, $fake, $clock, $mail, EventMail::claimInDb($pdo), null, 'warehouse', 'https://shop.example.com');
    $id = $newOrder('placed');
    $off->create($id);
    $no = (string) $orders->findById($id)->orderNo;
    $fake->status[$assign($id)] = 'shipped';
    $off->poll();
    $st = $pdo->prepare('SELECT COUNT(*) FROM shop_mail_events WHERE event_key = ?');
    $st->execute(['sms_shipped:' . $no]);
    $t->same(1, (int) $st->fetchColumn(), 'claimed once (so turning SMS on later does not send an old status)');
});

exit($t->finish());
