<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

use Pratyangi\Mail\EventMail;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Orders\StoredOrder;
use Pratyangi\Support\Clock;
use Pratyangi\Support\Logger;

/**
 * DL2 / p12: one Shiprocket order per PAID order, and the tracking poll that moves it along the timeline.
 * - create(): only for an order whose payment was verified and that the ERP accepted (PLACED; never a sold-out "paid, not fulfilled" one). The order row is
 *   claimed first (shipment_status = creating) with one conditional UPDATE, so two calls at once make at most one request; the waybill column is UNIQUE.
 *   A refused or failed request is logged and left as "failed" for retryPending(); the order itself stays paid.
 *   Never a second order: once Shiprocket may have it (it answered, or a request never finished), the row goes to "review" (logged as an error,
 *   with the waybill if known) and is never booked again automatically; someone checks the Shiprocket panel and fixes it by hand.
 * - poll(): reads open waybills, saves a newer status, and sends that status's email + SMS exactly once (claims in shop_mail_events).
 */
final class Shipments
{
    private const PAID = [StoredOrder::PLACED]; // paid AND taken by the ERP: a sold-out (paid, not fulfilled) or still-confirming order is never booked
    private const MAX_ATTEMPTS = 10;
    private const STALE = 900;
    private const RANK = ['created' => 0, 'packed' => 1, 'shipped' => 2, 'out' => 3, 'delivered' => 4];
    /** status => [email event (EventMail::order), SMS template or null]. Out for delivery has no SMS: its approved text asks for cash, and orders are prepaid. */
    private const NOTIFY = ['packed' => ['packed', null], 'shipped' => ['shipped', 'PF_SHIPPED'], 'out' => ['outForDelivery', null], 'delivered' => ['delivered', 'PF_DELIVERED'], 'rto' => ['returnedToOrigin', null]];

    /**
     * @param \Closure(string):bool $claim the once-only claim of shop_mail_events (EventMail::claimInDb)
     * @param (\Closure(string,string,array<string,string>):void)|null $sms mobile, template, values; null = SMS off (logged only)
     */
    public function __construct(
        private \PDO $pdo,
        private OrderRepo $orders,
        private ShippingClient $client,
        private Clock $clock,
        private EventMail $mail,
        private \Closure $claim,
        private ?\Closure $sms,
        private string $pickupName,
        private string $webUrl,
        private ?Logger $logger = null,
        private ?\Closure $parcel = null, // v54c: fn(int sarees): Zones::parcel(...) from the ERP settings; null = 0.5 kg per saree, 22 x 18 x 5
        private ?\Closure $hsn = null, // v54g: fn(string sku): ?string HSN from the catalogue
    ) {
    }

    /** Books the shipment of one paid order if it has none yet. Never throws. */
    public function create(int $orderId): void
    {
        $now = $this->clock->now();
        try {
            $st = $this->pdo->prepare("UPDATE shop_orders SET shipment_status = 'creating', shipment_claimed_at = ?, shipment_attempts = shipment_attempts + 1
                WHERE id = ? AND awb IS NULL AND status IN ('" . implode("','", self::PAID) . "') AND (paid_amount_paise IS NOT NULL OR payment_method = 'COD') AND shipment_attempts < " . self::MAX_ATTEMPTS . "
                AND (shipment_status IS NULL OR shipment_status = 'failed')");
            $st->execute([Clock::sql($now), $orderId]);
            if ($st->rowCount() !== 1) {
                return; // not paid, already booked, or another request is booking it now
            }
            $order = $this->orders->findById($orderId) ?? throw new \RuntimeException('order disappeared');
        } catch (\Throwable $e) {
            $this->logger?->channel('shipping')->error('shipment claim failed', ['orderId' => $orderId, 'exception' => get_class($e)]);
            return;
        }
        try {
            $st = $this->pdo->prepare('SELECT email, contact_email FROM shop_customers WHERE id = ?');
            $st->execute([$order->customerId]);
            $c = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
            $made = $this->client->createShipment([
                'orderNo' => $order->orderNo, 'orderDate' => gmdate('Y-m-d H:i', (int) $order->createdAt + 19800), 'name' => $order->shipTo['name'],
                'phone' => substr((string) preg_replace('/\D/', '', $order->shipTo['phone']), -10), 'email' => (string) (($c['email'] ?? '') ?: (($c['contact_email'] ?? '') ?: (string) $order->receiptEmail)),
                'address' => trim($order->shipTo['house'] . ', ' . $order->shipTo['street'], ', '), 'city' => $order->shipTo['city'], 'state' => $order->shipTo['state'],
                'pincode' => $order->shipTo['pincode'], 'subTotalPaise' => $order->totalPaise - $order->shippingPaise, 'shippingPaise' => $order->shippingPaise, // EP4g: goods after discount + shipping = the order total (v54f sent sub_total = paid, no shipping, no GST)
                'items' => array_map(fn (array $i): array => ['name' => (string) $i['name'], 'sku' => (string) $i['sku'], 'units' => (int) $i['quantity'], 'unitPaise' => (int) $i['unitPricePaise'],
                    'hsn' => $this->hsn !== null ? ($this->hsn)((string) $i['sku']) : null, 'taxPercent' => self::taxPercent($i) ?: self::orderTaxPercent($order)], $order->items),
                'pickupName' => $this->pickupName, 'cod' => $order->paymentMethod === 'COD', // COD-1: Shiprocket collects the order total in cash
            ] + ($this->parcel !== null ? ($this->parcel)(array_sum(array_column($order->items, 'quantity'))) : Zones::parcel(Zones::DEFAULT_RATES, array_sum(array_column($order->items, 'quantity')))));
        } catch (ShipmentMaybeBookedException $e) {
            $this->mark($orderId, 'review', $e->getMessage()); // may already exist at Shiprocket: check by hand, never create again
            $this->failed($order, 'review: ' . $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $reason = $e instanceof ShippingUnavailableException ? $e->getMessage() : get_class($e);
            $this->mark($orderId, 'failed', $reason, $reason === ShiprocketHttpClient::PAUSED); // a paused login is not a try: it must not use up the 10
            $this->failed($order, $reason); // p12 B8: the order stays placed; tools/shipments_job.php retries
            return;
        }
        try {
            $st = $this->pdo->prepare("UPDATE shop_orders SET sr_order_id = ?, sr_shipment_id = ?, courier = 'Shiprocket', shipment_status = 'created', shipment_error = NULL WHERE id = ? AND shipment_status = 'creating'");
            $st->execute([$made['orderId'], $made['shipmentId'], $orderId]);
            if ($st->rowCount() !== 1) {
                throw new \RuntimeException('claim lost');
            }
            $this->logger?->channel('shipping')->info('shiprocket.created', ['orderNo' => $order->orderNo, 'srOrderId' => $made['orderId']]);
        } catch (\Throwable $e) {
            $this->mark($orderId, 'review', 'created at Shiprocket, not saved: ' . $made['orderId']);
            $this->failed($order, 'created at Shiprocket ' . $made['orderId'] . ' but not saved');
        }
    }

    /** p12 B8: log shiprocket.create_failed and alert the shop once per order (retries do not repeat the email). */
    /** v54g: GST % of a line from its paise (prices include GST): tax / (gross - tax), whole percent; 0 when unknown. @param array<string,mixed> $i */
    public static function taxPercent(array $i): int
    {
        $gross = (int) $i['unitPricePaise'] * (int) $i['quantity'] - (int) ($i['discountPaise'] ?? 0);
        $tax = (int) ($i['taxPaise'] ?? 0);
        return $tax > 0 && $gross > $tax ? (int) round($tax * 100 / ($gross - $tax)) : 0;
    }

    /**
     * EP4g: the GST % for a line with no stored line tax: the order's goods GST (shop_orders.tax_paise, the same number the PFO invoice
     * total is built from) over the goods total after discount. shortcut: one rate for every line; per-line ERP rates if orders mix GST slabs.
     */
    public static function orderTaxPercent(StoredOrder $o): int
    {
        return self::taxPercent(['unitPricePaise' => $o->itemsTotalPaise, 'quantity' => 1, 'discountPaise' => $o->discountPaise, 'taxPaise' => $o->taxPaise]);
    }

    private function failed(StoredOrder $order, string $reason): void
    {
        $this->logger?->channel('shipping')->error('shiprocket.create_failed', ['orderNo' => $order->orderNo, 'reason' => $reason]);
        try {
            if (($this->claim)('sr_fail:' . $order->orderNo)) {
                $this->mail->order('staffAlert', \Pratyangi\Views\ShopInfo::email(), ['orderNo' => $order->orderNo, 'reason' => 'shiprocket: ' . $reason,
                    'paymentId' => (string) $order->paymentRef, 'paidPaise' => (int) $order->paidAmountPaise, 'totalPaise' => $order->totalPaise]);
            }
        } catch (\Throwable) {
        }
    }
    private function mark(int $orderId, string $status, string $reason, bool $refund = false): void
    {
        try {
            $this->pdo->prepare("UPDATE shop_orders SET shipment_status = ?, shipment_error = ?" . ($refund ? ", shipment_attempts = GREATEST(shipment_attempts - 1, 0)" : "") . " WHERE id = ? AND shipment_status = 'creating'")->execute([$status, substr($reason, 0, 160), $orderId]);
        } catch (\Throwable) {
        }
    }

    /**
     * The retry job: books every paid order that still has no shipment (new or failed). A request that never finished (claimed over 15 minutes ago)
     * may exist at Shiprocket, so it goes to "review" instead of being booked again. @return int orders tried
     */
    public function retryPending(int $limit = 20): int
    {
        $stale = $this->pdo->prepare("UPDATE shop_orders SET shipment_status = 'review', shipment_error = 'request did not finish: check Shiprocket before creating again'
            WHERE shipment_status = 'creating' AND awb IS NULL AND shipment_claimed_at < ?");
        $stale->execute([Clock::sql($this->clock->now() - self::STALE)]);
        if ($stale->rowCount() > 0) {
            $this->logger?->channel('shipping')->error('unfinished shipment requests need review', ['count' => $stale->rowCount()]);
        }
        $st = $this->pdo->query("SELECT id FROM shop_orders WHERE awb IS NULL AND status IN ('" . implode("','", self::PAID) . "') AND paid_amount_paise IS NOT NULL
            AND shipment_attempts < " . self::MAX_ATTEMPTS . " AND (shipment_status IS NULL OR shipment_status = 'failed') ORDER BY id LIMIT " . max(1, min(100, $limit)));
        $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->create((int) $id);
        }
        return count($ids);
    }

    /** The tracking job: one courier call for up to $limit open waybills; a newer status is saved and announced once. @return int status changes */
    public function poll(int $limit = 50): int
    {
        $rows = $this->pdo->query("SELECT id, awb, shipment_status FROM shop_orders WHERE awb IS NOT NULL AND shipment_status IN ('created', 'packed', 'shipped', 'out')
            ORDER BY last_tracked_at IS NOT NULL, last_tracked_at LIMIT " . max(1, min(100, $limit)))->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return 0;
        }
        try {
            $statuses = $this->client->track(array_map(static fn (array $r): string => (string) $r['awb'], $rows));
        } catch (ShippingUnavailableException $e) {
            $this->logger?->channel('shipping')->warn('tracking unavailable', ['reason' => $e->getMessage()]);
            return 0;
        }
        $now = Clock::sql($this->clock->now());
        $changes = 0;
        foreach ($rows as $r) {
            $old = (string) $r['shipment_status'];
            $new = $statuses[(string) $r['awb']] ?? null;
            $forward = $new !== null && $new !== $old && ($new === 'rto' || (isset(self::RANK[$new]) && self::RANK[$new] > self::RANK[$old]));
            if (!$forward) {
                $this->pdo->prepare('UPDATE shop_orders SET last_tracked_at = ? WHERE id = ?')->execute([$now, $r['id']]);
                continue;
            }
            $st = $this->pdo->prepare('UPDATE shop_orders SET shipment_status = ?, last_tracked_at = ? WHERE id = ? AND shipment_status = ?');
            $st->execute([$new, $now, $r['id'], $old]);
            if ($st->rowCount() === 1) {
                $changes++;
                $this->notify((int) $r['id'], (string) $new);
            }
        }
        return $changes;
    }

    /** The email and the SMS of one status change, each at most once per order and status. */
    private function notify(int $orderId, string $status): void
    {
        [$event, $template] = self::NOTIFY[$status] ?? [null, null];
        $order = $this->orders->findById($orderId);
        if ($event === null || $order === null) {
            return;
        }
        $st = $this->pdo->prepare('SELECT email, contact_email FROM shop_customers WHERE id = ?');
        $st->execute([$order->customerId]);
        $c = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
        $to = (string) (($c['email'] ?? '') ?: ($c['contact_email'] ?? '')); // an empty email falls back to the contact email
        $this->mail->order($event, $to, ['orderNo' => $order->orderNo, 'name' => $order->shipTo['name'], 'courier' => (string) $order->courier, 'awb' => (string) $order->awb,
            'trackingUrl' => rtrim($this->webUrl, '/') . '/account/orders/' . rawurlencode($order->orderNo)]);
        if ($template === null) {
            return;
        }
        $key = 'sms_' . $status . ':' . $order->orderNo;
        try {
            if (!($this->claim)($key)) {
                return;
            }
            $vars = $template === 'PF_SHIPPED' ? ['order' => $order->orderNo, 'courier' => (string) $order->courier, 'awb' => (string) $order->awb] : ['order' => $order->orderNo];
            if ($this->sms === null) {
                $this->logger?->channel('shipping')->info('sms not sent (SMS off)', ['template' => $template, 'orderNo' => $order->orderNo]);
                return;
            }
            ($this->sms)($order->shipTo['phone'], $template, $vars);
        } catch (\Throwable $e) {
            $this->logger?->channel('shipping')->warn('status sms failed', ['template' => $template, 'orderNo' => $order->orderNo, 'exception' => get_class($e)]);
        }
    }
}
