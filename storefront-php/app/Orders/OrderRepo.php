<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Support\Clock;

/** All SQL for shop_orders, shop_order_items and shop_razorpay_orders. Prepared statements only. Every state change is one conditional UPDATE. */
final class OrderRepo
{
    public function __construct(private \PDO $pdo, private Clock $clock)
    {
    }

    public function findByKey(int $customerId, string $key): ?StoredOrder
    {
        return $this->one('SELECT * FROM shop_orders WHERE customer_id = ? AND idempotency_key = ? LIMIT 1', [$customerId, $key]);
    }

    /** The orders the customer can see (a payment that never started or failed is not an order to them, as in GET /orders). */
    public function countForCustomer(int $customerId): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM shop_orders WHERE customer_id = ? AND status NOT IN ('FAILED', 'PAYMENT_PENDING', 'PAYMENT_EXPIRED')");
        $st->execute([$customerId]);
        return (int) $st->fetchColumn();
    }

    /** UI7b: My Orders, newest first (same visibility as countForCustomer). @return list<StoredOrder> */
    public function listForCustomer(int $customerId, int $limit = 50): array
    {
        $st = $this->pdo->prepare("SELECT id FROM shop_orders WHERE customer_id = ? AND status NOT IN ('FAILED', 'PAYMENT_PENDING', 'PAYMENT_EXPIRED') ORDER BY id DESC LIMIT " . max(1, min(100, $limit)));
        $st->execute([$customerId]);
        return array_values(array_filter(array_map(fn (mixed $id): ?StoredOrder => $this->findById((int) $id), $st->fetchAll(\PDO::FETCH_COLUMN))));
    }

    /** UI7b: one order of this customer by its number (owner only), same visibility as the list. */
    public function findForCustomer(int $customerId, string $orderNo): ?StoredOrder
    {
        return $this->one("SELECT * FROM shop_orders WHERE customer_id = ? AND order_no = ? AND status NOT IN ('FAILED', 'PAYMENT_PENDING', 'PAYMENT_EXPIRED') LIMIT 1", [$customerId, $orderNo]);
    }

    /** EP4g: a paid order by its number (ERP staff invoice download); null = unknown or never paid. */
    public function findPaidByOrderNo(string $orderNo): ?StoredOrder
    {
        return $this->one('SELECT * FROM shop_orders WHERE order_no = ? AND paid_at IS NOT NULL LIMIT 1', [$orderNo]);
    }

    public function findById(int $id): ?StoredOrder
    {
        return $this->one('SELECT * FROM shop_orders WHERE id = ? LIMIT 1', [$id]);
    }

    /** By ANY Razorpay order id ever issued for the order (the history table), so a late payment on a replaced id still finds it. $customerId null = any customer. */
    public function findByRazorpayOrderId(?int $customerId, string $razorpayOrderId): ?StoredOrder
    {
        return $this->one(
            'SELECT o.* FROM shop_razorpay_orders r JOIN shop_orders o ON o.id = r.order_id WHERE r.razorpay_order_id = ? AND o.payment_method = \'RAZORPAY\'' . ($customerId === null ? '' : ' AND o.customer_id = ?') . ' LIMIT 1', // COD-1: a COD order never matches a Razorpay event
            $customerId === null ? [$razorpayOrderId] : [$razorpayOrderId, $customerId],
        );
    }

    /**
     * Saves a new PAYMENT_PENDING order with its items. If this customer already used the key (two requests at once) the stored order comes back with created = false.
     * @param array<string,mixed> $o orderNo, customerId, key, itemsTotalPaise, taxPaise, totalPaise, shipTo, items
     * @return array{order:StoredOrder,created:bool}
     * @throws OrderNumberTakenException
     */
    public function create(array $o): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO shop_orders (order_no, customer_id, idempotency_key, payment_method, status, items_total_paise, tax_paise, total_paise,
                    ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, is_gift, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $o['orderNo'], $o['customerId'], $o['key'], ($o['paymentMethod'] ?? 'RAZORPAY') === 'COD' ? 'COD' : 'RAZORPAY', StoredOrder::PENDING, $o['itemsTotalPaise'], $o['taxPaise'], $o['totalPaise'],
                $o['shipTo']['name'], $o['shipTo']['phone'], $o['shipTo']['house'], $o['shipTo']['street'], $o['shipTo']['city'], $o['shipTo']['state'], $o['shipTo']['pincode'], ($o['shipTo']['isGift'] ?? false) ? 1 : 0,
                Clock::sql($this->clock->now()),
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $coupon = $o['coupon'] ?? null; // SF34: ['id', 'code', 'discountPaise']
            $item = $this->pdo->prepare($coupon === null ? 'INSERT INTO shop_order_items (order_id, sku, name, quantity, unit_price_paise, tax_paise, image_path, online_title) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT INTO shop_order_items (order_id, sku, name, quantity, unit_price_paise, tax_paise, image_path, online_title, discount_paise) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($o['items'] as $i) {
                $item->execute(array_merge([$id, $i['sku'], $i['name'], $i['quantity'], $i['unitPricePaise'], $i['taxPaise'] ?? 0, $i['imagePath'] ?? null, $i['onlineTitle'] ?? null], $coupon === null ? [] : [$i['discountPaise'] ?? 0]));
            }
            if (($o['shippingPaise'] ?? 0) > 0) { // p12 B5 (sql/018)
                $this->pdo->prepare('UPDATE shop_orders SET shipping_paise = ? WHERE id = ?')->execute([$o['shippingPaise'], $id]);
            }
            if (($o['codFeePaise'] ?? 0) > 0) { // COD-1 (sql/025)
                $this->pdo->prepare('UPDATE shop_orders SET cod_fee_paise = ? WHERE id = ?')->execute([$o['codFeePaise'], $id]);
            }
            if ($coupon !== null) {
                $this->pdo->prepare('UPDATE shop_orders SET discount_paise = ?, coupon_code = ? WHERE id = ?')->execute([$coupon['discountPaise'], $coupon['code'], $id]);
            }
            $this->pdo->commit();
        } catch (\Pratyangi\Http\ApiException $e) {
            $this->pdo->rollBack();
            throw $e;
        } catch (\PDOException $e) {
            $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) {
                if (str_contains((string) $e->getMessage(), 'uq_shop_orders_order_no')) {
                    throw new OrderNumberTakenException();
                }
                $existing = $this->findByKey($o['customerId'], $o['key']);
                if ($existing !== null) {
                    return ['order' => $existing, 'created' => false];
                }
            }
            throw $e;
        }
        return ['order' => $this->findById($id) ?? throw new \RuntimeException('order disappeared'), 'created' => true];
    }

    /** First Razorpay order of an order. False when another request saved one first. */
    public function setRazorpayOrder(int $id, string $razorpayOrderId, string $keyTag): bool
    {
        $this->history($id, $razorpayOrderId, $keyTag);
        return $this->change(
            'UPDATE shop_orders SET razorpay_order_id = ?, razorpay_key_tag = ?, razorpay_order_at = ? WHERE id = ? AND razorpay_order_id IS NULL AND status = ?',
            [$razorpayOrderId, $keyTag, Clock::sql($this->clock->now()), $id, StoredOrder::PENDING],
        );
    }

    /** Swaps the current Razorpay order for a new one; the old id stays in the history. False when the order moved on or was swapped already. */
    public function replaceRazorpayOrder(int $id, string $oldId, string $newId, string $keyTag): bool
    {
        $this->history($id, $newId, $keyTag);
        return $this->change(
            'UPDATE shop_orders SET razorpay_order_id = ?, razorpay_key_tag = ?, razorpay_order_at = ? WHERE id = ? AND razorpay_order_id = ? AND status = ?',
            [$newId, $keyTag, Clock::sql($this->clock->now()), $id, $oldId, StoredOrder::PENDING],
        );
    }

    /** PAYMENT_PENDING -> PAID_PLACING in one conditional update. True = this caller won and owns the ERP leg. */
    /** P7: an order not paid yet takes the fresh titles and photos of a new pricing (the ERP may rename a product between two Place Order taps). */
    public function refreshLines(int $orderId, array $lines): void
    {
        $st = $this->pdo->prepare("UPDATE shop_order_items i JOIN shop_orders o ON o.id = i.order_id SET i.name = ?, i.online_title = ?, i.image_path = COALESCE(?, i.image_path) WHERE i.order_id = ? AND i.sku = ? AND o.status = 'PAYMENT_PENDING'");
        foreach ($lines as $l) {
            $st->execute([mb_substr((string) $l['name'], 0, 200), isset($l['onlineTitle']) ? mb_substr((string) $l['onlineTitle'], 0, 200) : null, $l['imagePath'] ?? null, $orderId, $l['sku']]);
        }
    }

    public function markPaid(int $id, string $razorpayOrderId, string $paymentId, int $amountPaise): bool
    {
        return $this->change(
            'UPDATE shop_orders SET status = ?, payment_provider = \'razorpay\', payment_ref = ?, paid_amount_paise = ?, paid_at = ?, razorpay_order_id = ? WHERE id = ? AND status IN (?, ?)', // SF4: a capture after expiry still completes the order
            [StoredOrder::PAID_PLACING, $paymentId, $amountPaise, Clock::sql($this->clock->now()), $razorpayOrderId, $id, StoredOrder::PENDING, StoredOrder::EXPIRED],
        );
    }

    /** SF4: PAYMENT_PENDING orders with a Razorpay order, created before $before (unix time), oldest first. @return list<StoredOrder> */
    public function stalePending(float $before, int $limit = 50): array
    {
        $st = $this->pdo->prepare('SELECT id FROM shop_orders WHERE status = ? AND payment_method = \'RAZORPAY\' AND razorpay_order_id IS NOT NULL AND created_at < ? ORDER BY id LIMIT ' . max(1, min($limit, 500)));
        $st->execute([StoredOrder::PENDING, Clock::sql($before)]);
        return array_values(array_filter(array_map(fn (array $r): ?StoredOrder => $this->findById((int) $r['id']), $st->fetchAll(\PDO::FETCH_ASSOC))));
    }

    /** SF4: PAYMENT_PENDING -> PAYMENT_EXPIRED (only from pending: a paid order is never expired). */
    public function markExpired(int $id): bool
    {
        return $this->change('UPDATE shop_orders SET status = ? WHERE id = ? AND status = ?', [StoredOrder::EXPIRED, $id, StoredOrder::PENDING]);
    }

    /** SF4: the order-only receipt address (sql/012). False when the column is not there yet (the order still works). */
    public function setReceiptEmail(int $id, string $email): bool
    {
        try {
            return $this->pdo->prepare('UPDATE shop_orders SET receipt_email = ? WHERE id = ?')->execute([$email, $id]);
        } catch (\PDOException) {
            return false;
        }
    }

    /** p28: queue the ERP release of a refunded order. True only the first time (an order the ERP never got, or already queued / done, is false), so a repeat event does nothing. */
    public function queueErpCancel(int $id): bool
    {
        $st = $this->pdo->prepare("UPDATE shop_orders SET erp_cancel = 'PENDING', erp_cancel_attempts = 0 WHERE id = ? AND erp_order_id IS NOT NULL AND erp_cancel IS NULL");
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    /** @return list<StoredOrder> orders whose ERP release still has to be tried (the recovery job) */
    public function pendingErpCancels(int $limit = 50): array
    {
        $st = $this->pdo->prepare("SELECT id FROM shop_orders WHERE erp_cancel = 'PENDING' ORDER BY id LIMIT " . (int) $limit);
        $st->execute();
        return array_values(array_filter(array_map(fn (int $id): ?StoredOrder => $this->findById($id), $st->fetchAll(\PDO::FETCH_COLUMN))));
    }

    public function recordErpCancelAttempt(int $id): int
    {
        $this->pdo->prepare('UPDATE shop_orders SET erp_cancel_attempts = erp_cancel_attempts + 1 WHERE id = ?')->execute([$id]);
        $st = $this->pdo->prepare('SELECT erp_cancel_attempts FROM shop_orders WHERE id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    /** PENDING -> DONE | MANUAL, once (false when another run already finished it). */
    public function finishErpCancel(int $id, string $state): bool
    {
        $st = $this->pdo->prepare("UPDATE shop_orders SET erp_cancel = ? WHERE id = ? AND erp_cancel = 'PENDING'");
        $st->execute([$state, $id]);
        return $st->rowCount() === 1;
    }

    public function recordAttempt(int $id): void
    {
        $this->pdo->prepare('UPDATE shop_orders SET attempts = attempts + 1 WHERE id = ?')->execute([$id]);
    }

    public function markPlaced(int $id, int $erpOrderId, string $erpStatus): bool
    {
        return $this->change(
            'UPDATE shop_orders SET status = ?, erp_order_id = ?, erp_status = ?, placed_at = ? WHERE id = ? AND status = ?',
            [StoredOrder::PLACED, $erpOrderId, $erpStatus, Clock::sql($this->clock->now()), $id, StoredOrder::PAID_PLACING],
        );
    }

    /** SF4b: a captured payment whose amount/currency differs: PENDING/EXPIRED -> PAID_NOT_FULFILLED, failure_code amount-mismatch (a person reviews). */
    public function markReview(int $id, string $paymentId, int $amountPaise): bool
    {
        return $this->change(
            'UPDATE shop_orders SET status = ?, failure_code = ?, payment_provider = \'razorpay\', payment_ref = ?, paid_amount_paise = ?, paid_at = ? WHERE id = ? AND status IN (?, ?)',
            [StoredOrder::NOT_FULFILLED, 'amount-mismatch', $paymentId, $amountPaise, Clock::sql($this->clock->now()), $id, StoredOrder::PENDING, StoredOrder::EXPIRED],
        );
    }

    /**
     * GOLIVE2: claims the automatic refund of a lost-race order (status PAID_NOT_FULFILLED, failure_code out-of-stock). One winner:
     * nothing claimed yet, or FAILED, or a STARTED claim older than 15 minutes (the process died); at most 10 tries.
     */
    public function claimRefund(int $id): bool
    {
        $now = $this->clock->now();
        return $this->change(
            "UPDATE shop_orders SET refund_state = 'STARTED', refund_tries = refund_tries + 1, refund_started_at = ? WHERE id = ? AND status = ? AND failure_code = 'out-of-stock' AND payment_method = 'RAZORPAY'
             AND refund_tries < 10 AND (refund_state IS NULL OR refund_state = 'FAILED' OR (refund_state = 'STARTED' AND refund_started_at < ?))",
            [Clock::sql($now), $id, StoredOrder::NOT_FULFILLED, Clock::sql($now - 900)],
        );
    }

    /** GOLIVE2: the refund went through: PAID_NOT_FULFILLED -> REFUNDED_OUT_OF_STOCK, with Razorpay's refund id. */
    public function markRefundedOos(int $id, string $refundRef): bool
    {
        return $this->change("UPDATE shop_orders SET status = ?, refund_state = 'DONE', refund_ref = ? WHERE id = ? AND status = ? AND refund_state = 'STARTED'",
            [StoredOrder::REFUNDED_OOS, substr($refundRef, 0, 40), $id, StoredOrder::NOT_FULFILLED]);
    }

    /** GOLIVE2: Razorpay refused or could not be reached: FAILED (tools/recover_payments.php tries again; the order stays "Refund in progress"). */
    public function markRefundFailed(int $id): void
    {
        $this->pdo->prepare("UPDATE shop_orders SET refund_state = 'FAILED' WHERE id = ? AND refund_state = 'STARTED'")->execute([$id]);
    }

    /** GOLIVE3: how many refund attempts this order has had (the claim counts them). */
    public function refundTries(int $id): int
    {
        $st = $this->pdo->prepare('SELECT refund_tries FROM shop_orders WHERE id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    /** GOLIVE2 (review): the payment is already partly refunded: MANUAL, a person finishes it (never claimed or retried again). */
    public function markRefundManual(int $id): void
    {
        $this->pdo->prepare("UPDATE shop_orders SET refund_state = 'MANUAL' WHERE id = ? AND refund_state = 'STARTED'")->execute([$id]);
    }

    /** GOLIVE2: lost-race orders whose automatic refund should be tried (again). @return list<StoredOrder> */
    public function refundsToRetry(int $limit = 20): array
    {
        $st = $this->pdo->prepare("SELECT id FROM shop_orders WHERE status = ? AND failure_code = 'out-of-stock' AND payment_method = 'RAZORPAY' AND refund_tries < 10
            AND (refund_state IS NULL OR refund_state = 'FAILED' OR (refund_state = 'STARTED' AND refund_started_at < ?)) ORDER BY id LIMIT " . max(1, min($limit, 200)));
        $st->execute([StoredOrder::NOT_FULFILLED, Clock::sql($this->clock->now() - 900)]);
        return array_values(array_filter(array_map(fn (array $r): ?StoredOrder => $this->findById((int) $r['id']), $st->fetchAll(\PDO::FETCH_ASSOC))));
    }

    /** GOLIVE2: paid orders still waiting for the ERP (it was down): paid before $before. @return list<StoredOrder> */
    public function stalePlacing(float $before, int $limit = 50): array
    {
        $st = $this->pdo->prepare('SELECT id FROM shop_orders WHERE status = ? AND payment_method = \'RAZORPAY\' AND paid_at < ? ORDER BY id LIMIT ' . max(1, min($limit, 500)));
        $st->execute([StoredOrder::PAID_PLACING, Clock::sql($before)]);
        return array_values(array_filter(array_map(fn (array $r): ?StoredOrder => $this->findById((int) $r['id']), $st->fetchAll(\PDO::FETCH_ASSOC))));
    }

    /** @param list<string> $skus */
    public function markNotFulfilled(int $id, string $reason, array $skus): bool
    {
        return $this->change(
            'UPDATE shop_orders SET status = ?, failure_code = ?, failed_skus = ? WHERE id = ? AND status = ?',
            [StoredOrder::NOT_FULFILLED, $reason, json_encode($skus), $id, StoredOrder::PAID_PLACING],
        );
    }

    private function history(int $id, string $razorpayOrderId, string $keyTag): void
    {
        $order = $this->findById($id);
        $this->pdo->prepare('INSERT IGNORE INTO shop_razorpay_orders (order_id, razorpay_order_id, amount_paise, key_tag, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $razorpayOrderId, $order?->totalPaise ?? 0, $keyTag, Clock::sql($this->clock->now())]);
    }

    /** COD-1: the ERP took the COD order: PAYMENT_PENDING -> PLACED (COD orders only; never paid here: the courier collects). */
    public function markCodPlaced(int $id, int $erpOrderId, string $erpStatus): bool
    {
        return $this->change("UPDATE shop_orders SET status = ?, erp_order_id = ?, erp_status = ?, placed_at = ? WHERE id = ? AND status = ? AND payment_method = 'COD'",
            [StoredOrder::PLACED, $erpOrderId, $erpStatus, Clock::sql($this->clock->now()), $id, StoredOrder::PENDING]);
    }

    /**
     * COD-1: the ERP refused or could not be reached: PAYMENT_PENDING -> PAYMENT_EXPIRED (hidden from My Orders) with the reason.
     * $erpMayHaveIt = the request may have reached the ERP: queue an ERP cancel (the recovery job; an order the ERP never got answers "unknown" = done).
     */
    public function markCodFailed(int $id, string $reason, bool $erpMayHaveIt): bool
    {
        return $this->change("UPDATE shop_orders SET status = ?, failure_code = ?" . ($erpMayHaveIt ? ", erp_cancel = 'PENDING', erp_cancel_attempts = 0" : '') . " WHERE id = ? AND status = ? AND payment_method = 'COD'",
            [StoredOrder::EXPIRED, substr($reason, 0, 40), $id, StoredOrder::PENDING]);
    }

    /** COD-1: delivered = cash collected: paid_at + paid amount (the invoice opens). Once; COD orders only. */
    public function markCodPaid(int $id): bool
    {
        return $this->change("UPDATE shop_orders SET paid_at = ?, paid_amount_paise = total_paise, payment_provider = 'cod' WHERE id = ? AND payment_method = 'COD' AND status = ? AND paid_at IS NULL",
            [Clock::sql($this->clock->now()), $id, StoredOrder::PLACED]);
    }

    /** @param list<mixed> $params */
    private function change(string $sql, array $params): bool
    {
        $stmt = $this->pdo->prepare($sql);
        try {
            $stmt->execute($params);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return false; // the payment id or Razorpay order id already belongs to another order
            }
            throw $e;
        }
        return $stmt->rowCount() === 1;
    }

    /** @param list<mixed> $params */
    private function one(string $sql, array $params): ?StoredOrder
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $items = $this->pdo->prepare('SELECT sku, name, quantity, unit_price_paise, tax_paise, image_path FROM shop_order_items WHERE order_id = ? ORDER BY id');
        $items->execute([$row['id']]);
        $list = array_map(static fn (array $i): array => ['sku' => (string) $i['sku'], 'name' => (string) $i['name'], 'quantity' => (int) $i['quantity'], 'unitPricePaise' => (int) $i['unit_price_paise'], 'taxPaise' => (int) $i['tax_paise'], 'imagePath' => $i['image_path'] ?? null], $items->fetchAll(\PDO::FETCH_ASSOC));
        return StoredOrder::fromRow($row, $list);
    }

    /** p15 B4: the ERP's status (packed/shipped/delivered/cancelled), AWB and courier; last_tracked_at = this poll (the 60 s cache). */
    public function saveTracking(int $id, ?string $shipment, ?string $awb, ?string $courier, float $at, array $events = []): void
    {
        $this->pdo->prepare('UPDATE shop_orders SET shipment_status = ?, awb = COALESCE(?, awb), courier = COALESCE(?, courier), last_tracked_at = ? WHERE id = ?')
            ->execute([$shipment, $awb, $courier, Clock::sql($at), $id]);
        if ($events !== []) { // p16 (sql/019)
            $this->pdo->prepare('UPDATE shop_orders SET shipment_events = ? WHERE id = ?')->execute([json_encode($events), $id]);
        }
    }
}
