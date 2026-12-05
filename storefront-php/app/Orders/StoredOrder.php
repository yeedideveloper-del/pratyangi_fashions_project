<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Support\Clock;
use Pratyangi\Support\Money;

/** One row of shop_orders with its items. Money is whole paise; times are unix seconds (UTC). */
final class StoredOrder
{
    public const PENDING = 'PAYMENT_PENDING';
    public const PAID_PLACING = 'PAID_PLACING';
    public const PLACED = 'PLACED';
    public const NOT_FULFILLED = 'PAID_NOT_FULFILLED';
    /** States after a verified payment. */
    public const EXPIRED = 'PAYMENT_EXPIRED'; // SF4: no payment 30 min after checkout (tools/recover_payments.php); a late capture still completes it
    /** GOLIVE2: paid, the piece went to another buyer (ERP out of stock), the full amount refunded automatically ("Refunded - out of stock"). */
    public const REFUNDED_OOS = 'REFUNDED_OUT_OF_STOCK';
    public const PAID_STATES = [self::PAID_PLACING, self::PLACED, self::NOT_FULFILLED, self::REFUNDED_OOS];

    private const DTO_STATUS = [
        'PLACED' => 'placed', 'FAILED' => 'failed', 'PLACING' => 'confirming', 'UNCONFIRMED' => 'confirming',
        'PAYMENT_PENDING' => 'awaiting-payment', 'PAID_PLACING' => 'paid-confirming', 'PAID_NOT_FULFILLED' => 'paid-unfulfilled', 'PAYMENT_EXPIRED' => 'expired',
        'REFUNDED_OUT_OF_STOCK' => 'refunded-out-of-stock',
    ];

    /**
     * @param array<string,string> $shipTo name, phone, house, street, city, state, pincode
     * @param list<array{sku:string,name:string,quantity:int,unitPricePaise:int}> $items
     */
    public function __construct(
        public readonly int $id,
        public readonly string $orderNo,
        public readonly int $customerId,
        public readonly string $idempotencyKey,
        public readonly string $paymentMethod,
        public readonly string $status,
        public readonly int $itemsTotalPaise,
        public readonly int $taxPaise,
        public readonly int $totalPaise,
        public readonly array $shipTo,
        public readonly array $items,
        public readonly ?string $paymentRef,
        public readonly ?int $paidAmountPaise,
        public readonly ?float $paidAt,
        public readonly ?string $razorpayOrderId,
        public readonly ?string $razorpayKeyTag,
        public readonly ?float $razorpayOrderAt,
        public readonly float $createdAt,
        public readonly ?float $placedAt,
        // DL-prep (sql/009): the courier shipment; all null / 0 before it exists (or before 009 is applied)
        public readonly ?string $awb = null,
        public readonly ?string $courier = null,
        public readonly ?string $shipmentStatus = null,
        public readonly ?float $lastTrackedAt = null,
        public readonly ?string $receiptEmail = null, // SF4 (sql/012): where the order email goes when the account has no email
        public readonly int $discountPaise = 0, // SF34 (sql/015): coupon discount; totalPaise is already after it
        public readonly ?string $couponCode = null, // B2 (p9): sent to the ERP, which re-checks it
        public readonly int $shippingPaise = 0, // p12 B5 (sql/018): delivery charge; totalPaise includes it
        public readonly array $shipmentEvents = [], // p16 (sql/019): step => unix seconds, from the ERP's history
        public readonly int $codFeePaise = 0, // COD-1 (sql/025): the COD fee; totalPaise includes it
    ) {
    }

    /** @param array<string,mixed> $r @param list<array{sku:string,name:string,quantity:int,unitPricePaise:int}> $items */
    public static function fromRow(array $r, array $items): self
    {
        $time = static fn (mixed $v): ?float => $v === null ? null : Clock::fromSql((string) $v);
        return new self(
            (int) $r['id'], (string) $r['order_no'], (int) $r['customer_id'], (string) $r['idempotency_key'], (string) $r['payment_method'], (string) $r['status'],
            (int) $r['items_total_paise'], (int) $r['tax_paise'], (int) $r['total_paise'],
            ['name' => (string) $r['ship_name'], 'phone' => (string) $r['ship_phone'], 'house' => (string) $r['ship_house'], 'street' => (string) $r['ship_street'],
                'city' => (string) $r['ship_city'], 'state' => (string) $r['ship_state'], 'pincode' => (string) $r['ship_pincode'], 'isGift' => (bool) ($r['is_gift'] ?? false)],
            $items,
            $r['payment_ref'] === null ? null : (string) $r['payment_ref'],
            $r['paid_amount_paise'] === null ? null : (int) $r['paid_amount_paise'],
            $time($r['paid_at']),
            $r['razorpay_order_id'] === null ? null : (string) $r['razorpay_order_id'],
            $r['razorpay_key_tag'] === null ? null : (string) $r['razorpay_key_tag'],
            $time($r['razorpay_order_at']),
            (float) $time($r['created_at']),
            $time($r['placed_at']),
            isset($r['awb']) ? (string) $r['awb'] : null,
            isset($r['courier']) ? (string) $r['courier'] : null,
            isset($r['shipment_status']) ? (string) $r['shipment_status'] : null,
            $time($r['last_tracked_at'] ?? null),
            isset($r['receipt_email']) ? (string) $r['receipt_email'] : null,
            (int) ($r['discount_paise'] ?? 0),
            isset($r['coupon_code']) ? (string) $r['coupon_code'] : null,
            (int) ($r['shipping_paise'] ?? 0),
            is_array($ev = json_decode((string) ($r['shipment_events'] ?? ''), true)) ? array_filter($ev, 'is_int') : [],
            (int) ($r['cod_fee_paise'] ?? 0),
        );
    }

    /** "house, street, city, state - pincode" (the one address text the ERP keeps). */
    public function addressText(): string
    {
        $s = $this->shipTo;
        return $s['house'] . ', ' . $s['street'] . ', ' . $s['city'] . ', ' . $s['state'] . ' - ' . $s['pincode'];
    }

    /**
     * The order as the browser sees it (docs/API_CONTRACT.md 2.5). No ERP ids, attempts, failure codes, customer id or idempotency key.
     * @return array<string,mixed>
     */
    public function toDto(): array
    {
        return [
            'orderNo' => $this->orderNo,
            'status' => self::DTO_STATUS[$this->status] ?? 'confirming',
            'paymentMethod' => $this->paymentMethod === 'RAZORPAY' ? 'RAZORPAY' : 'COD',
            'paid' => $this->paidAt !== null,
            'paidAt' => $this->paidAt === null ? null : Clock::iso($this->paidAt),
            'itemsTotal' => Money::hundredths($this->itemsTotalPaise),
            'tax' => Money::hundredths($this->taxPaise),
            'total' => Money::hundredths($this->totalPaise),
            'items' => array_map(static fn (array $i): array => [
                'sku' => $i['sku'], 'name' => $i['name'], 'quantity' => $i['quantity'],
                'unitPrice' => Money::hundredths($i['unitPricePaise']), 'lineTotal' => Money::hundredths($i['unitPricePaise'] * $i['quantity']),
            ], $this->items),
            'shipTo' => ['name' => $this->shipTo['name'], 'phone' => $this->shipTo['phone'], 'address' => $this->addressText()],
            'createdAt' => Clock::iso($this->createdAt),
            'placedAt' => $this->placedAt === null ? null : Clock::iso($this->placedAt),
        ] + ($this->codFeePaise > 0 ? ['codFee' => Money::hundredths($this->codFeePaise)] : []); // COD-1
    }
}
