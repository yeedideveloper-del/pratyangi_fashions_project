<?php
declare(strict_types=1);

namespace Pratyangi\Payments;

use Pratyangi\Address\AddressRepo;
use Pratyangi\Erp\ErpException;
use Pratyangi\Erp\ErpNotConfiguredException;
use Pratyangi\Erp\ErpOrderRejectedException;
use Pratyangi\Erp\ErpPort;
use Pratyangi\Http\ApiException;
use Pratyangi\Orders\OrderNumberTakenException;
use Pratyangi\Orders\OrderPricer;
use Pratyangi\Orders\OrderProblem;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Orders\StoredOrder;
use Pratyangi\Support\Clock;
use Pratyangi\Support\Logger;

/**
 * Online payment with Razorpay (the Node payments/service.ts, same rules): the customer pays FIRST, then the order goes to the ERP as PAID.
 *  start   save the order as PAYMENT_PENDING (ERP prices, a copy of the address), make ONE Razorpay order for it. Nothing reaches the ERP.
 *  verify  the browser's word is never believed: signature, then Razorpay is asked for the payment itself (amount, currency, order, captured).
 *          One conditional update moves PAYMENT_PENDING to PAID_PLACING (one winner); only the winner asks the ERP, with payment_status PAID.
 *  ERP     placed -> PLACED. Out of stock (sold / reserved by another order) -> PAID_NOT_FULFILLED + automatic full refund (GOLIVE2, autoRefund);
 *          unknown SKU / product inactive -> PAID_NOT_FULFILLED (refund by hand, logged payment.refund_needed).
 *          Anything else (outage, lost answer, config, other refusal) leaves PAID_PLACING ("confirming") to be retried with the SAME order number. Never "sold out".
 */
final class PaymentService
{
    private const REUSE_SECONDS = 1800;
    /** SF3: erp_status of a placed order whose ERP total differs from the amount paid (a person checks it). */
    public const NEEDS_REVIEW = 'NEEDS_REVIEW_TOTAL_MISMATCH';
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // no look-alikes (0/O, 1/I/L)

    /** @param \Closure():string|null $newOrderNo tests pass their own @param \Closure(StoredOrder):void|null $onPlaced called once when the ERP has taken the order (the confirmation email) */
    public function __construct(
        private OrderRepo $orders,
        private ErpPort $erp,
        private RazorpayPort $razorpay,
        private AddressRepo $addresses,
        private string $keyId,
        private string $keySecret,
        private Clock $clock,
        private Logger $logger,
        private ?\Closure $newOrderNo = null,
        private ?\Closure $onPlaced = null,
        private ?\Closure $onPayFailed = null, // SF3: (StoredOrder, paymentId) once Razorpay itself says the payment failed
        private ?\Closure $onNeedsRefund = null, // SF4b: (StoredOrder, reason) money taken, no ERP order: alert info@ (+ the customer, except amount-mismatch)
        private ?\Closure $onErpCancelManual = null, // p28: (StoredOrder, 'packed' | 'unreachable') refunded, but the ERP still holds the stock: alert info@
    ) {
    }

    /** p28: tries to release the ERP's reservation of a refunded order before a person is told. */
    public const ERP_CANCEL_MAX_ATTEMPTS = 5;

    /**
     * SF3: the browser saw Razorpay's payment.failed (there is no webhook yet). The browser is not believed: Razorpay is asked for the payment;
     * only a payment of THIS customer's order that Razorpay reports as failed calls onPayFailed. Anything else is ignored quietly.
     */
    public function reportFailed(?int $customerId, string $razorpayOrderId, string $paymentId): void
    {
        $order = $this->orders->findByRazorpayOrderId($customerId, $razorpayOrderId);
        if ($order === null || $order->status !== StoredOrder::PENDING) {
            return;
        }
        try {
            $payment = $this->razorpay->fetchPayment($paymentId);
        } catch (RazorpayException) {
            return;
        }
        if ($payment['status'] === 'failed' && $payment['orderId'] === $razorpayOrderId) {
            try {
                ($this->onPayFailed)?->__invoke($order, $paymentId);
            } catch (\Throwable $e) {
                $this->logger->channel('payment')->warn('payment.failed_hook_failed', ['orderNo' => $order->orderNo, 'exception' => get_class($e), 'where' => basename($e->getFile()) . ':' . $e->getLine()]);
            }
        }
    }

    /** hex HMAC-SHA256 of "order_id|payment_id" with the key secret, compared in constant time. */
    public static function signatureOk(string $orderId, string $paymentId, string $signature, string $secret): bool
    {
        return $orderId !== '' && $paymentId !== '' && $signature !== '' && $secret !== ''
            && hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $secret), $signature);
    }

    /**
     * @param list<array{sku:string,quantity:int}> $lines
     * @return array{order:StoredOrder,razorpay:?array{keyId:string,orderId:string,amountPaise:int,currency:string},replay:bool}
     */
    /** SF19-7: a gift order is never cash on delivery (the receiver did not agree to pay). COD is off; any future COD path calls this first. */
    public static function assertMethodAllowed(string $method, bool $isGift): void
    {
        if ($isGift && strtoupper($method) === 'COD') {
            throw OrderProblem::invalid('Cash on delivery is not available for gift orders. Please pay online.');
        }
    }

    /** SF34: set only with COUPONS_ENABLED=true; null = a coupon in the request is ignored */
    public ?\Pratyangi\Coupons\Coupons $coupons = null;
    /** p12 B5: fn(int goodsPaiseAfterCoupon): int delivery charge (Config::shippingPaise); null = no charge */
    public ?\Closure $shippingFor = null;
    /** p12 B7: fn(string pincode): bool true only when the courier said "not serviceable" (down / not set = allowed) */
    public ?\Closure $pinBlocked = null;
    /** GOLIVE2: fn(StoredOrder, string refundId): the automatic out-of-stock refund went through (customer email + SMS, owner note). Failures use onNeedsRefund. */
    public ?\Closure $onAutoRefunded = null;
    /** SMS-WIRE-1b: (StoredOrder, refund paise from the refund entity, webhook outcome) on every refund.processed of a known order */
    public ?\Closure $onRefundProcessed = null;

    public function start(int $customerId, string $key, int $addressId, array $lines, ?string $receiptEmail = null, mixed $coupon = null, string $customerEmail = '', ?int $shownShippingPaise = null): array
    {
        $existing = $this->orders->findByKey($customerId, $key);
        if ($existing !== null) {
            if ($existing->paymentMethod !== 'RAZORPAY') { // COD-1: this checkout attempt already became a COD order: never a Razorpay order for it
                throw new ApiException(409, 'This checkout was already used for cash on delivery. Please reload the page.', null, null, 'method-changed');
            }
            return $this->resume($existing, $lines);
        }
        [$address, $priced, $couponRow, $shipping] = $this->quote('RAZORPAY', $customerId, $addressId, $lines, $receiptEmail, $coupon, $customerEmail, $shownShippingPaise);
        $saved = $this->save($customerId, $key, $address, $priced, $couponRow, $shipping);
        if (!$saved['created']) {
            return $this->resume($saved['order'], $lines); // two requests with the same key at once: follow the first one's order
        }
        if ($receiptEmail !== null && !$this->orders->setReceiptEmail($saved['order']->id, $receiptEmail)) {
            $this->logger->channel('payment')->warn('payment.receipt_email_not_saved', ['orderNo' => $saved['order']->orderNo]); // sql/012 not applied yet
        }
        return ['replay' => false] + $this->ensureRazorpayOrder($saved['order'], $saved['order']->totalPaise);
    }

    /**
     * COD-1: a cash-on-delivery order. The caller (PaymentController) has already checked the shop switch and the OTP; here: the ERP's COD
     * settings ($cod = Rates::cod(): {maxPaise, feePaise}, null = off), not a gift, the pincode takes COD ($codPinOk), total incl. the fee
     * at most the max. Then the order is saved and sent to the ERP at once (payment "COD"): no Razorpay. ERP down = refused, honestly.
     * A repeat with the same key returns the same order (and asks the ERP again with the same order number if it is still pending).
     * @param array{maxPaise:int,feePaise:int}|null $cod @param \Closure(string pincode, int sarees):bool $codPinOk
     * @return array{order:StoredOrder,replay:bool}
     */
    public function startCod(int $customerId, string $key, int $addressId, array $lines, ?array $cod, \Closure $codPinOk, ?string $receiptEmail = null, mixed $coupon = null, string $customerEmail = '', ?int $shownShippingPaise = null, ?int $shownFeePaise = null): array
    {
        $existing = $this->orders->findByKey($customerId, $key);
        if ($existing !== null) {
            if ($existing->paymentMethod !== 'COD') {
                throw new ApiException(409, 'This checkout was already used for online payment. Please reload the page.', null, null, 'method-changed');
            }
            if ($existing->status === StoredOrder::EXPIRED) { // COD-1: this attempt was refused / the ERP was down: never shown as placed; the page starts a new attempt
                throw new ApiException(503, 'We could not place your cash on delivery order right now. Nothing was ordered. Please try again in a few minutes or pay online.', null, null, 'cod-unavailable', null, true);
            }
            return ['order' => $existing->status === StoredOrder::PENDING ? $this->placeCod($existing) : $existing, 'replay' => true];
        }
        if ($cod === null) {
            throw OrderProblem::disabled('cod-off', 'Cash on delivery is not available right now. Please pay online.');
        }
        [$address, $priced, $couponRow, $shipping] = $this->quote('COD', $customerId, $addressId, $lines, $receiptEmail, $coupon, $customerEmail, $shownShippingPaise);
        if ($shownFeePaise !== null && $shownFeePaise !== $cod['feePaise']) { // the shop changed the fee since the page showed it: show the new total first
            throw new ApiException(409, 'The cash on delivery fee is now ' . ($cod['feePaise'] > 0 ? '₹' . number_format($cod['feePaise'] / 100, $cod['feePaise'] % 100 ? 2 : 0) : 'free') . '. Check the new total and place the order again.', null, null, 'cod-fee-changed');
        }
        $priced['totalPaise'] += $cod['feePaise'];
        if ($priced['totalPaise'] > $cod['maxPaise']) {
            throw OrderProblem::invalid('Cash on delivery is available for orders up to ₹' . number_format($cod['maxPaise'] / 100) . '. Please pay online.');
        }
        if (!$codPinOk($address->pincode, (int) array_sum(array_column($priced['lines'], 'quantity')))) {
            throw OrderProblem::invalid('Cash on delivery is not available for this pincode. Please pay online.');
        }
        $saved = $this->save($customerId, $key, $address, $priced, $couponRow, $shipping, $cod['feePaise']);
        if ($saved['created'] && $receiptEmail !== null) {
            $this->orders->setReceiptEmail($saved['order']->id, $receiptEmail);
        }
        $order = $saved['order'];
        return ['order' => $order->status === StoredOrder::PENDING ? $this->placeCod($order) : $order, 'replay' => !$saved['created']];
    }

    /** COD-1: true when this checkout attempt (customer + key) already has an order. */
    public function hasOrderForKey(int $customerId, string $key): bool
    {
        return $this->orders->findByKey($customerId, $key) !== null;
    }

    /** COD-1: the ERP leg of a pending COD order. Taken = PLACED (+ confirmation hook). Refused or unreachable = the order is closed and the customer is told. */
    private function placeCod(StoredOrder $order): StoredOrder
    {
        $log = $this->logger->channel('payment');
        try {
            $created = $this->erp->createOrder([
                'orderNo' => $order->orderNo, 'customerName' => $order->shipTo['name'], 'customerMobile' => $order->shipTo['phone'], 'shippingAddress' => $order->addressText(),
                'items' => array_map(static fn (array $i): array => ['sku' => $i['sku'], 'quantity' => $i['quantity']], $order->items),
                'orderAmountPaise' => $order->totalPaise, 'shippingPaise' => $order->shippingPaise, 'couponCode' => $order->couponCode ?? '', 'customerEmail' => $order->receiptEmail ?? '',
                'paymentStatus' => 'COD', 'paymentMethod' => 'COD', 'codFeePaise' => $order->codFeePaise, 'isGift' => false,
            ]);
        } catch (ErpOrderRejectedException $e) {
            $this->orders->markCodFailed($order->id, 'cod-' . $e->kind, false);
            $log->warn('payment.cod_refused', ['orderNo' => $order->orderNo, 'reason' => $e->kind]);
            if ($e->kind === 'out-of-stock') {
                throw $e->skus === [] ? OrderProblem::invalid('Sorry, an item in your bag has just sold out. Please check your bag.') : OrderProblem::outOfStock($e->skus);
            }
            throw OrderProblem::invalid($e->kind === 'cod-refused' ? 'Cash on delivery is not available for this order right now. Please pay online.' : 'We could not place this order. Please check your bag or pay online.');
        } catch (ErpException|ErpNotConfiguredException $e) {
            // the request may have reached the ERP: close the order here and let the recovery job cancel it there (unknown there = nothing to do)
            $this->orders->markCodFailed($order->id, 'cod-erp-down', $e instanceof ErpException);
            $log->warn('payment.cod_erp_down', ['orderNo' => $order->orderNo, 'kind' => $e instanceof ErpException ? $e->kind : 'not-configured']);
            throw new ApiException(503, 'We could not place your cash on delivery order right now. Nothing was ordered. Please try again in a few minutes or pay online.', null, null, 'cod-unavailable', null, true);
        }
        $total = $created['totalPaise'] ?? null;
        if ($total !== null && $total !== $order->totalPaise) {
            $log->error('payment.cod_erp_total_mismatch', ['orderNo' => $order->orderNo, 'orderPaise' => $order->totalPaise, 'erpTotalPaise' => $total]);
        }
        $this->orders->markCodPlaced($order->id, $created['erpOrderId'], $total !== null && $total !== $order->totalPaise ? self::NEEDS_REVIEW : $created['status']);
        $done = $this->orders->findById($order->id) ?? $order;
        $this->placedHook($done);
        return $done;
    }

    /** @return array{0:\Pratyangi\Address\Address,1:array<string,mixed>,2:?array,3:int} address, priced lines (total incl. shipping), coupon, shipping */
    private function quote(string $method, int $customerId, int $addressId, array $lines, ?string $receiptEmail, mixed $coupon, string $customerEmail, ?int $shownShippingPaise): array
    {
        $address = $this->addresses->findById($customerId, $addressId);
        if ($address === null) {
            throw OrderProblem::invalid('Choose a delivery address from your saved addresses.');
        }
        self::assertMethodAllowed($method, $address->isGift);
        if ($this->pinBlocked !== null && ($this->pinBlocked)($address->pincode)) { // p12 B7: courier says no = no order, nothing charged
            throw new ApiException(422, \Pratyangi\Shipping\PincodeCheck::NOT_SERVICEABLE, 'pincode', null, 'not-serviceable');
        }
        $priced = OrderPricer::price($this->erp, $lines);

        // a soft early check so nobody is sent to pay for something already gone; the ERP's own atomic check at the ERP leg is the real one
        try {
            // SF1: a colour line ("SKU@id") is checked against that colour's online pieces (asked by the product SKU)
            $available = $this->erp->getAvailability(array_values(array_unique(array_map(static fn (array $l): string => \Pratyangi\Catalog\Colours::split($l['sku'])[0], $priced['lines']))));
            $shortLines = array_filter($priced['lines'], static fn (array $l): bool => ($available[$l['sku']] ?? 0) < $l['quantity']);
            $short = array_values(array_map(static fn (array $l): string => $l['sku'], $shortLines));
            if ($short !== []) {
                $colourGone = array_values(array_map(static fn (array $l): string => $l['name'], array_filter($shortLines, static fn (array $l): bool => str_contains($l['sku'], '@'))));
                throw $colourGone === [] ? OrderProblem::outOfStock($short) : OrderProblem::colourSoldOut($short, $colourGone);
            }
        } catch (ErpException|ErpNotConfiguredException) {
            $this->logger->channel('payment')->warn('payment.stock_precheck_unavailable');
        }

        // SF34: the discount is worked out and saved on the order before any Razorpay amount exists; the use is claimed in the order's own transaction
        $couponRow = null;
        if ($this->coupons !== null && $coupon !== null && $coupon !== '') {
            $couponRow = $this->coupons->quote(array_map(static fn (array $l): array => ['sku' => $l['sku'], 'quantity' => $l['quantity']], $priced['lines']), $address->phone, $customerEmail !== '' ? $customerEmail : (string) $receiptEmail, $coupon, // p9b: review step = DELIVERY phone + account/receipt email, before any Razorpay order
                $priced['itemsTotalPaise']);
            $priced['lines'] = \Pratyangi\Coupons\Coupons::split($priced['lines'], $couponRow['discountPaise']);
            $priced['taxPaise'] = array_sum(array_column($priced['lines'], 'taxPaise'));
            $priced['totalPaise'] = $priced['itemsTotalPaise'] - $couponRow['discountPaise'];
        }
        $shipping = $this->shippingFor === null ? 0 : ($this->shippingFor)($priced['totalPaise'], array_sum(array_column($priced['lines'], 'quantity')), $address->pincode); // v54: zone + qty; after coupon; the Razorpay amount includes it
        if ($shownShippingPaise !== null && $shownShippingPaise !== $shipping) { // v54: the shop changed the charge since the page worked it out: show the new total first, charge nothing
            throw new ApiException(409, 'The delivery charge is now ' . ($shipping > 0 ? '₹' . number_format($shipping / 100, $shipping % 100 ? 2 : 0) : 'free') . '. Check the new total and press Pay again.', null, null, 'shipping-changed');
        }
        $priced['totalPaise'] += $shipping;
        return [$address, $priced, $couponRow, $shipping];
    }

    /** @return array{order:StoredOrder,created:bool} */
    private function save(int $customerId, string $key, \Pratyangi\Address\Address $address, array $priced, ?array $couponRow, int $shipping, ?int $codFeePaise = null): array
    {
        $saved = null;
        for ($attempt = 0; $attempt < 3 && $saved === null; $attempt++) {
            try {
                $saved = $this->orders->create([
                    'orderNo' => $this->newOrderNo !== null ? ($this->newOrderNo)() : self::makeOrderNo(),
                    'customerId' => $customerId,
                    'key' => $key,
                    'itemsTotalPaise' => $priced['itemsTotalPaise'],
                    'taxPaise' => $priced['taxPaise'],
                    'totalPaise' => $priced['totalPaise'],
                    'shippingPaise' => $shipping,
                    'shipTo' => ['name' => $address->recipientName, 'phone' => $address->phone, 'house' => $address->house, 'street' => $address->street,
                        'city' => $address->city, 'state' => $address->state, 'pincode' => $address->pincode, 'isGift' => $address->isGift],
                    'items' => array_map(static fn (array $l): array => ['sku' => $l['sku'], 'name' => mb_substr($l['name'], 0, 200), 'quantity' => $l['quantity'], 'unitPricePaise' => $l['unitPricePaise'], 'taxPaise' => $l['taxPaise'], 'discountPaise' => $l['discountPaise'] ?? 0, 'imagePath' => $l['imagePath'] ?? null, 'onlineTitle' => isset($l['onlineTitle']) ? mb_substr($l['onlineTitle'], 0, 200) : null], $priced['lines']),
                    'coupon' => $couponRow,
                ] + ($codFeePaise !== null ? ['paymentMethod' => 'COD', 'codFeePaise' => $codFeePaise] : []));
            } catch (OrderNumberTakenException) {
            }
        }
        if ($saved === null) {
            throw new \RuntimeException('could not make a free order number');
        }
        return $saved;
    }

    /**
     * @param array{orderId:string,paymentId:string,signature:string} $input
     * @return array{order:StoredOrder,outcome:string}
     */
    public function verify(int $customerId, array $input): array
    {
        // someone else's order, or none: the same answer
        $order = $this->orders->findByRazorpayOrderId($customerId, $input['orderId']);
        if ($order === null) {
            throw ApiException::notFound('We could not find that order.');
        }
        $signatureOk = self::signatureOk($input['orderId'], $input['paymentId'], $input['signature'], $this->keySecret);

        if (in_array($order->status, StoredOrder::PAID_STATES, true)) {
            // already paid: no call to Razorpay. A paid order whose ERP leg is unfinished is tried again now.
            if ($signatureOk) {
                $this->noteDuplicate($order, $input['paymentId']);
            }
            $done = $this->completeErp($order);
            return ['order' => $done, 'outcome' => self::outcomeOf($done)];
        }
        if (!$signatureOk) {
            throw new ApiException(400, 'We could not verify this payment. Please try again.', null, null, 'payment-signature');
        }
        try {
            $payment = $this->razorpay->fetchPayment($input['paymentId']);
        } catch (RazorpayException $e) {
            $this->logger->channel('payment')->warn('payment.fetch_failed', ['orderNo' => $order->orderNo, 'provider' => 'razorpay', 'endpoint' => 'payments/{id}', 'kind' => $e->kind, 'reason' => $e->getMessage()]);
            throw new ApiException(503, 'We could not confirm your payment just now. If money was deducted, do not pay again: try again in a moment.', null, null, 'provider-unavailable', null, true);
        }
        $verdict = $this->judge($order, $input['orderId'], $payment, $input['paymentId']);
        if ($verdict === 'mismatch') {
            throw $this->mismatch($order);
        }
        if ($verdict === 'pending') {
            return ['order' => $order, 'outcome' => 'pending'];
        }
        $won = $this->orders->markPaid($order->id, $input['orderId'], $payment['id'], $payment['amountPaise']);
        $current = $this->orders->findById($order->id) ?? throw new \RuntimeException('order disappeared');
        if ($won && $order->status === StoredOrder::EXPIRED) {
            $done = $this->lateCapture($current);
            return ['order' => $done, 'outcome' => self::outcomeOf($done)];
        }
        if (!$won) {
            if ($current->status === StoredOrder::PENDING) {
                $this->logger->channel('payment')->error('payment.mismatch', ['orderNo' => $current->orderNo, 'paymentId' => $payment['id']]); // the payment id is on another order
                throw $this->mismatch($current);
            }
            $this->noteDuplicate($current, $payment['id']);
            return ['order' => $current, 'outcome' => self::outcomeOf($current)]; // the loser never calls the ERP; the winner does
        }
        $done = $this->completeErp($current);
        return ['order' => $done, 'outcome' => self::outcomeOf($done)];
    }

    /**
     * SF4: the server-side path of the browser's verify (webhook, recovery job): Razorpay is asked for the payment itself, then the same
     * conditional PENDING/EXPIRED -> PAID_PLACING update (one winner) and the same ERP leg. Never throws for a payment problem: it returns
     * placed | paid-confirming | paid-unfulfilled | pending | mismatch | unknown-order | unavailable. Safe to call any number of times.
     */
    public function settle(string $razorpayOrderId, string $paymentId, string $via): string
    {
        $log = $this->logger->channel('payment');
        $order = $this->orders->findByRazorpayOrderId(null, $razorpayOrderId);
        if ($order === null) {
            $log->warn('payment.settle_unknown_order', ['via' => $via]);
            return 'unknown-order';
        }
        if (in_array($order->status, StoredOrder::PAID_STATES, true)) {
            if ($order->paymentRef !== $paymentId) {
                $this->noteDuplicate($order, $paymentId);
            }
            return self::outcomeOf($this->completeErp($order)); // already paid: only an unfinished ERP leg is tried again
        }
        try {
            $payment = $this->razorpay->fetchPayment($paymentId);
        } catch (RazorpayException $e) {
            $log->warn('payment.fetch_failed', ['orderNo' => $order->orderNo, 'kind' => $e->kind, 'via' => $via]);
            return 'unavailable';
        }
        $verdict = $this->judge($order, $razorpayOrderId, $payment, $paymentId);
        if ($verdict !== 'ok') {
            return $verdict; // mismatch is logged by judge(); pending = authorized, not captured
        }
        $won = $this->orders->markPaid($order->id, $razorpayOrderId, $payment['id'], $payment['amountPaise']);
        $current = $this->orders->findById($order->id) ?? throw new \RuntimeException('order disappeared');
        if (!$won) {
            if (!in_array($current->status, StoredOrder::PAID_STATES, true)) {
                $log->error('payment.mismatch', ['orderNo' => $current->orderNo, 'paymentId' => $payment['id'], 'via' => $via]);
                return 'mismatch';
            }
            return self::outcomeOf($current); // the browser (or another event) won; it owns the ERP leg
        }
        $log->info('payment.settled', ['orderNo' => $current->orderNo, 'via' => $via]);
        if ($order->status === StoredOrder::EXPIRED) {
            return self::outcomeOf($this->lateCapture($current));
        }
        return self::outcomeOf($this->completeErp($current));
    }

    /**
     * SF4: one recovery pass. PAYMENT_PENDING orders older than 10 minutes: a captured payment on their Razorpay order completes them
     * (settle); an authorized one waits; none at all after 30 minutes -> PAYMENT_EXPIRED. Paid orders whose ERP leg is unfinished are left
     * to verify / the webhook (completeErp is idempotent). @return array<string,int> counts per outcome
     */
    public function recover(): array
    {
        $now = $this->clock->now();
        $counts = [];
        foreach ($this->orders->stalePending($now - 600) as $order) {
            try {
                $payments = $this->razorpay->fetchOrderPayments((string) $order->razorpayOrderId);
            } catch (RazorpayException $e) {
                $this->logger->channel('payment')->warn('payment.recover_fetch_failed', ['orderNo' => $order->orderNo, 'kind' => $e->kind]);
                $counts['unavailable'] = ($counts['unavailable'] ?? 0) + 1;
                continue;
            }
            $captured = array_values(array_filter($payments, static fn (array $p): bool => $p['status'] === 'captured'));
            $waiting = array_filter($payments, static fn (array $p): bool => in_array($p['status'], ['created', 'authorized'], true));
            if ($captured !== []) {
                $outcome = $this->settle((string) $order->razorpayOrderId, $captured[0]['id'], 'recovery');
            } elseif ($waiting === [] && $order->createdAt < $now - 1800) {
                $outcome = $this->orders->markExpired($order->id) ? 'expired' : 'changed';
                $this->logger->channel('payment')->info('payment.expired', ['orderNo' => $order->orderNo]);
            } else {
                $outcome = 'waiting';
            }
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }
        foreach ($this->orders->stalePlacing($now - 120) as $order) { // GOLIVE2: paid while the ERP was down: ask the ERP again (same order number)
            $done = $this->completeErp($order);
            $outcome = 'placing_' . self::outcomeOf($done);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }
        foreach ($this->orders->refundsToRetry() as $order) { // GOLIVE2: automatic out-of-stock refunds that failed (Razorpay down) or never finished
            $outcome = 'refund_' . $this->autoRefund($order);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }
        foreach ($this->orders->pendingErpCancels() as $order) { // p28: refunded orders whose ERP release has not worked yet
            $outcome = 'erp_cancel_' . $this->tryErpCancel($order);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * SF4: a Razorpay webhook call. The signature is HMAC-SHA256 of the raw body with the webhook secret (an empty secret refuses all).
     * payment.captured / order.paid -> settle(); payment.failed -> the failed hook (once per payment id). Every event is logged by name only.
     * @return string the outcome (also when the event is ignored)
     */
    public static function webhookSignatureOk(string $rawBody, ?string $signature, ?string $secret): bool
    {
        return $secret !== null && $secret !== '' && $signature !== null && $signature !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    /** @param array<string,mixed> $event the decoded webhook body (signature already checked) */
    public function webhook(array $event): string
    {
        $name = is_string($event['event'] ?? null) ? $event['event'] : '';
        $payment = $event['payload']['payment']['entity'] ?? null;
        $paymentId = is_array($payment) && is_string($payment['id'] ?? null) ? $payment['id'] : '';
        $orderId = is_array($payment) && is_string($payment['order_id'] ?? null) ? $payment['order_id'] : (string) ($event['payload']['order']['entity']['id'] ?? '');
        $outcome = 'ignored';
        if ($paymentId !== '' && $orderId !== '') {
            if ($name === 'payment.captured' || $name === 'order.paid') {
                $outcome = $this->settle($orderId, $paymentId, 'webhook');
            } elseif ($name === 'payment.failed') {
                $this->reportFailed(null, $orderId, $paymentId);
                $outcome = 'failed-noted';
            } elseif ($name === 'refund.processed' && is_array($payment)) {
                if (self::fullyRefunded($payment)) {
                    $outcome = $this->releaseErpOnRefund($orderId); // p28: a FULL refund frees the pieces the ERP reserved for this order
                }
                $refunded = $this->onRefundProcessed === null ? null : $this->orders->findByRazorpayOrderId(null, $orderId);
                if ($refunded !== null) { // SMS-WIRE-1b: the cancel SMS decides on its own (ERP cancelled, full amount, once); it never fails the webhook
                    try {
                        ($this->onRefundProcessed)($refunded, (int) ($event['payload']['refund']['entity']['amount'] ?? 0), $outcome);
                    } catch (\Throwable $e) {
                        $this->logger->channel('payment')->warn('payment.refund_sms_failed', ['exception' => get_class($e)]);
                    }
                }
            }
        }
        $this->logger->channel('payment')->info('payment.webhook', ['event' => substr($name, 0, 40), 'outcome' => $outcome]); // no ids of cards, no amounts
        return $outcome;
    }

    /** p28: Razorpay's payment entity says the whole amount went back (refund_status full, or amount_refunded >= amount). @param array<string,mixed> $payment */
    private static function fullyRefunded(array $payment): bool
    {
        $amount = (int) ($payment['amount'] ?? 0);
        return (($payment['refund_status'] ?? null) === 'full') || ($amount > 0 && (int) ($payment['amount_refunded'] ?? 0) >= $amount);
    }

    /** p28: a fully refunded order that the ERP holds stock for: queue the release once and try it now (the recovery job retries). */
    private function releaseErpOnRefund(string $razorpayOrderId): string
    {
        $order = $this->orders->findByRazorpayOrderId(null, $razorpayOrderId);
        if ($order === null || !$this->orders->queueErpCancel($order->id)) {
            return 'refund-noted'; // unknown order, no ERP order, or already queued / released: nothing to do (safe to repeat)
        }
        return 'erp-' . $this->tryErpCancel($order);
    }

    /**
     * p28: one try. cancelled / already = done; 409 (picked, packed or dispatched) = the refund stands, one staff alert, a person handles the return;
     * ERP down or refusing = stays PENDING for the recovery job, and after ERP_CANCEL_MAX_ATTEMPTS one staff alert. Never throws.
     */
    public function tryErpCancel(StoredOrder $order): string
    {
        $attempts = $this->orders->recordErpCancelAttempt($order->id);
        $log = $this->logger->channel('payment');
        try {
            $result = $this->erp->cancelOrder($order->orderNo, $order->paymentMethod === 'RAZORPAY'); // COD-1: a COD order was never paid: not "refunded"
        } catch (\Throwable $e) {
            $log->warn('payment.erp_cancel_failed', ['orderNo' => $order->orderNo, 'attempt' => $attempts, 'exception' => get_class($e)]);
            if ($attempts >= self::ERP_CANCEL_MAX_ATTEMPTS) {
                $this->erpCancelManual($order, 'unreachable');
                return 'manual';
            }
            return 'retry';
        }
        if ($result === 'dispatched') {
            $log->warn('payment.erp_cancel_too_late', ['orderNo' => $order->orderNo]);
            $this->erpCancelManual($order, 'packed');
            return 'manual';
        }
        $this->orders->finishErpCancel($order->id, 'DONE');
        $log->info('payment.erp_cancel_done', ['orderNo' => $order->orderNo, 'result' => $result]);
        return 'done';
    }

    private function erpCancelManual(StoredOrder $order, string $kind): void
    {
        if (!$this->orders->finishErpCancel($order->id, 'MANUAL')) {
            return; // another run already told the staff
        }
        try {
            ($this->onErpCancelManual)?->__invoke($order, $kind);
        } catch (\Throwable $e) {
            $this->logger->channel('payment')->warn('payment.erp_cancel_alert_failed', ['orderNo' => $order->orderNo, 'exception' => get_class($e)]);
        }
    }

    private function placedHook(StoredOrder $o): void
    {
        try {
            ($this->onPlaced)?->__invoke($o);
        } catch (\Throwable $e) {
            $this->logger->channel('payment')->warn('payment.placed_hook_failed', ['orderNo' => $o->orderNo, 'exception' => get_class($e), 'where' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
    }

    /** The ERP leg of an order that is PAID_PLACING. Records the ERP's answer; an ERP failure never throws. */
    public function completeErp(StoredOrder $order): StoredOrder
    {
        if ($order->status !== StoredOrder::PAID_PLACING || $order->paymentMethod !== 'RAZORPAY') { // COD-1: a COD order has its own ERP leg (placeCod)
            return $order;
        }
        $latest = $this->orders->findById($order->id); // another request may have finished the job meanwhile
        if ($latest === null || $latest->status !== StoredOrder::PAID_PLACING) {
            return $latest ?? $order;
        }
        $this->orders->recordAttempt($order->id);
        $log = $this->logger->channel('payment');
        try {
            $created = $this->erp->createOrder([
                'orderNo' => $order->orderNo,
                'customerName' => $order->shipTo['name'],
                'customerMobile' => $order->shipTo['phone'],
                'shippingAddress' => $order->addressText(),
                'items' => array_map(static fn (array $i): array => ['sku' => $i['sku'], 'quantity' => $i['quantity']], $order->items),
                'orderAmountPaise' => $order->totalPaise,
                'shippingPaise' => $order->shippingPaise, // p12 B5: a separate ERP line; ERP total = goods + shipping
                'couponCode' => $order->couponCode ?? '', // B2 (p9): coupon orders go to the ERP (hold removed)
                'customerEmail' => $order->receiptEmail ?? '', // shortcut: account email is not on the order, so the ERP matches this order by phone; store it on the order if email-only limits matter
                'paymentStatus' => 'PAID', // verified and recorded: never COD for an online order
                'isGift' => $order->shipTo['isGift'] ?? false,
            ]);
            // SF3: the ERP's own total must equal the amount paid to the paisa; a difference is never accepted silently: logged and flagged for a person
            $paid = $order->paidAmountPaise ?? $order->totalPaise;
            $erpTotal = $created['totalPaise'] ?? null;
            $mismatch = $erpTotal !== null && $erpTotal !== $paid;
            if ($mismatch) {
                $log->error('payment.erp_total_mismatch', ['orderNo' => $order->orderNo, 'paidPaise' => $paid, 'erpTotalPaise' => $erpTotal]);
            }
            $this->orders->markPlaced($order->id, $created['erpOrderId'], $mismatch ? self::NEEDS_REVIEW : $created['status']);
            $this->placedHook($this->orders->findById($order->id) ?? $order); // placed: mail/SMS already claimed, now books the courier
        } catch (ErpOrderRejectedException $e) {
            // SF4b: a final refusal (COLOUR_SOLD_OUT, out of stock, unknown SKU) = paid, needs refund + alerts. Config/outage stay "confirming" (retried: may still ship).
            if ($e->kind === 'out-of-stock') {
                $this->lostRace($order, $e->skus); // GOLIVE2: the piece went to another buyer (sold / reserved): automatic full refund
            } elseif ($e->isFinal()) {
                $this->needsRefund($order, $e->kind, $e->skus);
            } else {
                // not proof that nothing can be shipped, and the money is taken: stays "confirming"; a person is told. Never shown as "sold out".
                $log->error('payment.erp_refused_paid_order', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'reason' => $e->kind, 'class' => $e->kind === 'retryable' ? 'retryable' : 'config']);
                $this->placedHook($latest); // P8: retried later; the claims stop a resend
            }
        } catch (ErpException|ErpNotConfiguredException $e) {
            // not sent, down, or the answer was lost: stays PAID_PLACING and is retried with the SAME order number
            $kind = $e instanceof ErpException ? $e->kind : 'not-configured';
            if (in_array($kind, ['auth', 'disabled', 'not-configured'], true)) {
                // 401 / 503 / no order key: a configuration problem on our side or the ERP's, never "sold out"; the order stays paid and waits
                $log->error('payment.erp_config_error', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'kind' => $kind]);
            } else {
                $log->warn('payment.erp_leg_pending', ['orderNo' => $order->orderNo, 'outageKind' => $kind]);
            }
            $this->placedHook($latest); // P8: ERP down/config = still confirmed; only a final refusal (needsRefund) gets no confirmation
        }
        return $this->orders->findById($order->id) ?? $order;
    }

    /** GOLIVE2: PAID_PLACING -> PAID_NOT_FULFILLED (out-of-stock, one winner), then the automatic refund. @param list<string> $skus */
    private function lostRace(StoredOrder $order, array $skus): void
    {
        if (!$this->orders->markNotFulfilled($order->id, 'out-of-stock', $skus)) {
            return;
        }
        $this->logger->channel('payment')->warn('payment.lost_race', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef]);
        $this->autoRefund($this->orders->findById($order->id) ?? $order);
    }

    /**
     * GOLIVE2: the full refund of a lost-race order, at most once: claimed in the database (one process at a time), Razorpay is asked what was
     * already refunded first (a lost answer of an earlier try is not refunded again), and the refund carries an idempotency key per order.
     * Razorpay refusing or down = FAILED: the owner is alerted, the customer gets the honest "we will refund", the recovery job tries again.
     * @return string done | already | failed | manual | skipped
     */
    public function autoRefund(StoredOrder $order): string
    {
        if ($order->paymentMethod !== 'RAZORPAY') {
            return 'skipped'; // COD-1: nothing was paid online: never a Razorpay refund
        }
        if (!$this->orders->claimRefund($order->id)) {
            return 'skipped'; // another process holds it, it is done, or 10 tries are used up
        }
        $log = $this->logger->channel('payment');
        $amount = $order->paidAmountPaise ?? $order->totalPaise;
        try {
            $payment = $this->razorpay->fetchPayment((string) $order->paymentRef);
            $refunded = (int) ($payment['refundedPaise'] ?? 0);
            if ($refunded > 0 && $refunded < $amount) { // review: a person decides, once; never retried, never a second partial refund
                $this->orders->markRefundManual($order->id);
                $log->error('payment.auto_refund_manual', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'refundedPaise' => $refunded, 'amountPaise' => $amount]);
                $this->alert($this->orders->findById($order->id) ?? $order, 'out-of-stock: payment already PARTLY refunded, finish by hand');
                return 'manual';
            }
            $existing = null; // GOLIVE3: a refund Razorpay already lists for this payment
            if ($refunded < $amount) {
                // GOLIVE3: the second guard, independent of Razorpay's idempotency header: any refund listed on the payment = no new refund
                try {
                    $listed = $this->razorpay->fetchRefunds((string) $order->paymentRef);
                } catch (RazorpayException $e) {
                    $this->orders->markRefundFailed($order->id);
                    $log->warn('payment.refund_list_failed', ['orderNo' => $order->orderNo, 'kind' => $e->kind]);
                    if ($this->orders->refundTries($order->id) >= 3) { // a short Razorpay hiccup is retried quietly; the third failure alerts the owner
                        $this->alert($this->orders->findById($order->id) ?? $order, 'out-of-stock: Razorpay refund list unreachable, refund not sent yet');
                    }
                    return 'failed';
                }
                if ($listed !== []) {
                    $refunded = $amount; // a refund exists: never a second one; the order is marked with that refund
                    $existing = $listed[0]['id'];
                }
            }
            $ref = $refunded >= $amount ? ($existing ?? 'already-refunded')
                : $this->razorpay->refund((string) $order->paymentRef, $amount, 'pf-oos-' . $order->orderNo, ['orderNo' => $order->orderNo, 'reason' => 'out-of-stock'])['id'];
        } catch (RazorpayException $e) {
            $this->orders->markRefundFailed($order->id);
            $log->error('payment.auto_refund_failed', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'kind' => $e->kind]);
            $this->alert($this->orders->findById($order->id) ?? $order, 'out-of-stock: AUTOMATIC REFUND FAILED');
            return 'failed';
        }
        if (!$this->orders->markRefundedOos($order->id, $ref)) { // review: the row moved meanwhile (a person, or a reclaimed attempt): tell nobody twice
            $log->warn('payment.auto_refund_state_moved', ['orderNo' => $order->orderNo, 'refund' => $ref]);
            return 'skipped';
        }
        $log->info('payment.auto_refunded', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'amountPaise' => $amount, 'refund' => $ref]);
        $done = $this->orders->findById($order->id) ?? $order;
        try {
            ($this->onAutoRefunded)?->__invoke($done, $ref);
        } catch (\Throwable $e) {
            $log->warn('payment.refund_hook_failed', ['orderNo' => $order->orderNo, 'exception' => get_class($e)]);
        }
        return $ref === 'already-refunded' || $existing !== null ? 'already' : 'done';
    }

    /** SF4b: captured after the order expired (stock may be gone): no ERP order, paid - needs refund. */
    private function lateCapture(StoredOrder $order): StoredOrder
    {
        $this->needsRefund($order, 'late-capture', []);
        return $this->orders->findById($order->id) ?? $order;
    }

    /** SF4b: PAID_PLACING -> PAID_NOT_FULFILLED ("paid - needs refund"), logged, alert hook once. Never auto-refunds. @param list<string> $skus */
    private function needsRefund(StoredOrder $order, string $reason, array $skus): void
    {
        if (!$this->orders->markNotFulfilled($order->id, $reason, $skus)) {
            return;
        }
        $this->logger->channel('payment')->error('payment.refund_needed', ['orderNo' => $order->orderNo, 'paymentId' => $order->paymentRef, 'amountPaise' => $order->paidAmountPaise ?? $order->totalPaise, 'reason' => $reason]);
        $this->alert($this->orders->findById($order->id) ?? $order, $reason);
    }

    private function alert(StoredOrder $order, string $reason): void
    {
        try {
            ($this->onNeedsRefund)?->__invoke($order, $reason);
        } catch (\Throwable $e) {
            $this->logger->channel('payment')->warn('payment.alert_hook_failed', ['orderNo' => $order->orderNo, 'exception' => get_class($e)]);
        }
    }

    public static function outcomeOf(StoredOrder $o): string
    {
        return match ($o->status) {
            StoredOrder::PLACED => 'placed',
            StoredOrder::NOT_FULFILLED, StoredOrder::REFUNDED_OOS => 'not-fulfilled',
            StoredOrder::PAID_PLACING => 'confirming',
            default => 'pending',
        };
    }

    /**
     * @param list<array{sku:string,quantity:int}> $lines
     * @return array{order:StoredOrder,razorpay:?array{keyId:string,orderId:string,amountPaise:int,currency:string},replay:bool}
     */
    private function resume(StoredOrder $existing, array $lines): array
    {
        if ($existing->paymentMethod !== 'RAZORPAY') {
            throw OrderProblem::keyReused('This checkout was started with a different payment method. Please go back and start again.');
        }
        if (!self::sameBag($existing, $lines)) {
            throw OrderProblem::keyReused('This checkout was already started with a different bag. Please go back to your bag and start again.');
        }
        if ($existing->status !== StoredOrder::PENDING) {
            return ['order' => $existing, 'razorpay' => null, 'replay' => true];
        }
        try { // P7: the same checkout tapped again after an ERP rename keeps the old title unless refreshed here
            $this->orders->refreshLines($existing->id, OrderPricer::price($this->erp, $lines)['lines']);
            $existing = $this->orders->findById($existing->id) ?? $existing;
        } catch (\Throwable) {
        }
        $fresh = $this->freshTotal($lines);
        return ['replay' => true] + $this->ensureRazorpayOrder($existing, $fresh === null ? null : $fresh - $existing->discountPaise + $existing->shippingPaise); // SF34, p12 B5
    }

    /**
     * Makes or reuses the Razorpay order of a PAYMENT_PENDING order. A replaced order is swapped in on the SAME local order (one conditional
     * update); every id ever issued stays in shop_razorpay_orders.
     * @return array{order:StoredOrder,razorpay:?array{keyId:string,orderId:string,amountPaise:int,currency:string}}
     */
    private function ensureRazorpayOrder(StoredOrder $order, ?int $freshTotalPaise): array
    {
        $keyTag = substr($this->keyId, -6);
        $current = $order;
        if ($current->razorpayOrderId === null) {
            $id = $this->makeRazorpayOrder($current);
            // first writer wins: a second request that made its own Razorpay order leaves an unpaid orphan, and uses the saved one
            $this->orders->setRazorpayOrder($current->id, $id, $keyTag);
            $current = $this->orders->findById($current->id) ?? throw new \RuntimeException('order disappeared');
        } elseif (!$this->canReuse($current, $freshTotalPaise, $keyTag)) {
            $id = $this->makeRazorpayOrder($current);
            if ($this->orders->replaceRazorpayOrder($current->id, (string) $current->razorpayOrderId, $id, $keyTag)) {
                $this->logger->channel('payment')->info('payment.razorpay_order_replaced', ['orderNo' => $current->orderNo]);
            }
            $current = $this->orders->findById($current->id) ?? throw new \RuntimeException('order disappeared');
            if ($current->status !== StoredOrder::PENDING) {
                return ['order' => $current, 'razorpay' => null]; // it moved on meanwhile (paid)
            }
        }
        return ['order' => $current, 'razorpay' => ['keyId' => $this->keyId, 'orderId' => (string) $current->razorpayOrderId, 'amountPaise' => $current->totalPaise, 'currency' => 'INR']];
    }

    private function makeRazorpayOrder(StoredOrder $order): string
    {
        try {
            return $this->razorpay->createOrder($order->totalPaise, $order->orderNo, ['order_no' => $order->orderNo])['id'];
        } catch (RazorpayException $e) {
            $this->logger->channel('payment')->warn('payment.razorpay_order_failed', ['orderNo' => $order->orderNo, 'provider' => 'razorpay', 'endpoint' => 'orders', 'kind' => $e->kind, 'reason' => $e->getMessage()]); // p19: reason is fixed text with the HTTP status, never a key
            throw new ApiException(503, "Payment couldn't start. Please try again in a minute.", null, null, 'provider-unavailable', null, true);
        }
    }

    /**
     * May the saved Razorpay order be handed out again? Only if: made with the CURRENT key; Razorpay, asked now, still has it created/attempted with our
     * amount and INR (a 4xx or any other state: no; unreachable: the other checks decide); it is under 30 minutes old; and the freshly priced bag still
     * equals the stored total. A Razorpay order already PAID is never replaced.
     */
    private function canReuse(StoredOrder $order, ?int $freshTotalPaise, string $keyTag): bool
    {
        if ($order->razorpayKeyTag !== $keyTag) {
            return false;
        }
        try {
            $seen = $this->razorpay->fetchOrder((string) $order->razorpayOrderId);
            if ($seen['status'] === 'paid') {
                $this->logger->channel('payment')->warn('payment.retry_but_razorpay_order_paid', ['orderNo' => $order->orderNo]);
                throw new ApiException(409, 'We have received your payment and are confirming your order. Please do not pay again.', null, null, 'payment-received');
            }
            if (!in_array($seen['status'], ['created', 'attempted'], true) || $seen['amountPaise'] !== $order->totalPaise || $seen['currency'] !== 'INR') {
                return false;
            }
        } catch (RazorpayException $e) {
            if ($e->kind === 'rejected' || $e->kind === 'auth') {
                return false;
            }
            $this->logger->channel('payment')->warn('payment.razorpay_order_fetch_failed', ['orderNo' => $order->orderNo, 'kind' => $e->kind]);
        }
        $age = $order->razorpayOrderAt === null ? null : $this->clock->now() - $order->razorpayOrderAt;
        if ($age === null || $age >= self::REUSE_SECONDS || $age < -60) {
            return false;
        }
        return $freshTotalPaise !== null && $freshTotalPaise === $order->totalPaise;
    }

    /** What the bag prices at now, for the reuse check. A failure is not an error here: the order is simply not reused. */
    private function freshTotal(array $lines): ?int
    {
        try {
            return OrderPricer::price($this->erp, $lines)['totalPaise'];
        } catch (ApiException) {
            $this->logger->channel('payment')->warn('payment.retry_price_unavailable');
            return null;
        }
    }

    /**
     * @param array{id:string,orderId:?string,amountPaise:int,currency:string,status:string} $payment
     * @return 'ok'|'pending'|'mismatch'
     */
    private function judge(StoredOrder $order, string $razorpayOrderId, array $payment, string $expectedPaymentId): string
    {
        if ($payment['orderId'] !== $razorpayOrderId || $payment['amountPaise'] !== $order->totalPaise || $payment['currency'] !== 'INR' || $payment['id'] !== $expectedPaymentId) {
            $this->logger->channel('payment')->error('payment.mismatch', ['orderNo' => $order->orderNo, 'paymentId' => $payment['id']]);
            // SF4b: money captured on THIS Razorpay order but wrong amount/currency: never to the ERP; "needs review" + alert to info@
            if ($payment['status'] === 'captured' && $payment['orderId'] === $razorpayOrderId && $payment['id'] === $expectedPaymentId
                && $this->orders->markReview($order->id, $payment['id'], $payment['amountPaise'])) {
                $this->alert($this->orders->findById($order->id) ?? $order, 'amount-mismatch');
            }
            return 'mismatch';
        }
        if ($payment['status'] === 'captured') {
            return 'ok';
        }
        if ($payment['status'] === 'authorized') {
            // taken from the customer but not captured: nothing is paid yet, and this server never captures
            $this->logger->channel('payment')->warn('payment.authorized_not_captured', ['orderNo' => $order->orderNo, 'paymentId' => $payment['id']]);
            return 'pending';
        }
        $this->logger->channel('payment')->warn('payment.not_captured', ['orderNo' => $order->orderNo, 'paymentId' => $payment['id'], 'status' => $payment['status']]);
        return 'mismatch';
    }

    private function mismatch(StoredOrder $order): ApiException
    {
        return new ApiException(409, 'We could not confirm this payment. If money was deducted, contact us with order number ' . $order->orderNo . '.', null, null, 'payment-mismatch');
    }

    /** A captured payment id different from the one already recorded: keep the first, say so loudly (the second needs a manual refund). */
    private function noteDuplicate(StoredOrder $order, string $paymentId): void
    {
        if ($order->paymentRef !== null && $order->paymentRef !== $paymentId) {
            $this->logger->channel('payment')->error('payment.duplicate', ['orderNo' => $order->orderNo, 'keptPaymentId' => $order->paymentRef, 'otherPaymentId' => $paymentId]);
        }
    }

    /** @param list<array{sku:string,quantity:int}> $lines */
    private static function sameBag(StoredOrder $stored, array $lines): bool
    {
        $wanted = [];
        foreach ($lines as $l) {
            $wanted[$l['sku']] = ($wanted[$l['sku']] ?? 0) + $l['quantity'];
        }
        if (count($wanted) !== count($stored->items)) {
            return false;
        }
        foreach ($stored->items as $item) {
            if (($wanted[$item['sku']] ?? null) !== $item['quantity']) {
                return false;
            }
        }
        return true;
    }

    private static function makeOrderNo(): string
    {
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return 'PF-' . $code;
    }
}
