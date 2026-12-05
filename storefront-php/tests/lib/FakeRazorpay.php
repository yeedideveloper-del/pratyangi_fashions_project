<?php
declare(strict_types=1);

use Pratyangi\Payments\RazorpayException;
use Pratyangi\Payments\RazorpayPort;

/** An in-memory Razorpay for tests ONLY: no network, no real key. The test plays the customer with pay(). */
final class FakeRazorpay implements RazorpayPort
{
    /** @var array<string,array{amount:int,status:string}> */
    public array $orders = [];
    /** @var array<string,array{orderId:?string,amount:int,currency:string,status:string}> */
    public array $payments = [];
    public int $createCalls = 0;
    public int $fetchPaymentCalls = 0;
    public bool $failCreate = false;
    public bool $failFetchPayment = false;
    /** GOLIVE2: refunds made (paymentId => list of [amount, key]); failRefund = Razorpay unreachable; loseRefundAnswer = refunded but the answer is lost */
    public array $refunds = [];
    public int $refundCalls = 0;
    public bool $failRefund = false;
    public bool $loseRefundAnswer = false;
    /** GOLIVE3: refunds Razorpay lists without amount_refunded showing them yet (paymentId => list of [id, amount]); failRefundList = the list call fails */
    public array $listedOnly = [];
    public bool $failRefundList = false;
    public int $refundListCalls = 0;
    private int $seq = 0;

    public function createOrder(int $amountPaise, string $receipt, array $notes): array
    {
        $this->createCalls++;
        if ($this->failCreate) {
            throw new RazorpayException('Razorpay could not be reached', 'unreachable');
        }
        $id = 'order_Fake' . str_pad((string) ++$this->seq, 10, '0', STR_PAD_LEFT);
        $this->orders[$id] = ['amount' => $amountPaise, 'status' => 'created'];
        return ['id' => $id, 'amountPaise' => $amountPaise, 'currency' => 'INR'];
    }

    public function fetchOrder(string $orderId): array
    {
        if (!isset($this->orders[$orderId])) {
            throw new RazorpayException('Razorpay refused the request (HTTP 400)', 'rejected');
        }
        return ['id' => $orderId, 'amountPaise' => $this->orders[$orderId]['amount'], 'currency' => 'INR', 'status' => $this->orders[$orderId]['status']];
    }

    public function fetchPayment(string $paymentId): array
    {
        $this->fetchPaymentCalls++;
        if ($this->failFetchPayment) {
            throw new RazorpayException('Razorpay could not be reached', 'unreachable');
        }
        if (!isset($this->payments[$paymentId])) {
            throw new RazorpayException('Razorpay refused the request (HTTP 400)', 'rejected');
        }
        $p = $this->payments[$paymentId];
        return ['id' => $paymentId, 'orderId' => $p['orderId'], 'amountPaise' => $p['amount'], 'currency' => $p['currency'], 'status' => $p['status'], 'refundedPaise' => array_sum(array_column($this->refunds[$paymentId] ?? [], 0))];
    }

    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array
    {
        $this->refundCalls++;
        if ($this->failRefund) {
            throw new RazorpayException('Razorpay could not be reached', 'unreachable');
        }
        foreach ($this->refunds[$paymentId] ?? [] as [$amount, $key]) {
            if ($key === $idempotencyKey) { // like Razorpay: the same key = the same refund
                return ['id' => 'rfnd_Fake' . substr(md5($key), 0, 10), 'amountPaise' => $amount];
            }
        }
        $this->refunds[$paymentId][] = [$amountPaise, $idempotencyKey];
        if ($this->loseRefundAnswer) {
            $this->loseRefundAnswer = false;
            throw new RazorpayException('Razorpay did not answer in time', 'timeout');
        }
        return ['id' => 'rfnd_Fake' . substr(md5($idempotencyKey), 0, 10), 'amountPaise' => $amountPaise];
    }

    public function fetchRefunds(string $paymentId): array
    {
        $this->refundListCalls++;
        if ($this->failRefundList) {
            throw new RazorpayException('Razorpay could not be reached', 'unreachable');
        }
        $out = array_map(static fn (array $r): array => ['id' => 'rfnd_Fake' . substr(md5($r[1]), 0, 10), 'amountPaise' => $r[0]], $this->refunds[$paymentId] ?? []);
        foreach ($this->listedOnly[$paymentId] ?? [] as [$id, $amount]) {
            $out[] = ['id' => $id, 'amountPaise' => $amount];
        }
        return $out;
    }

    /** SF4: the payments of one Razorpay order (the recovery job asks this). */
    public function fetchOrderPayments(string $orderId): array
    {
        if ($this->failFetchPayment) {
            throw new RazorpayException('Razorpay could not be reached', 'unreachable');
        }
        $out = [];
        foreach ($this->payments as $id => $p) {
            if ($p['orderId'] === $orderId) {
                $out[] = ['id' => $id, 'orderId' => $orderId, 'amountPaise' => $p['amount'], 'currency' => $p['currency'], 'status' => $p['status']];
            }
        }
        return $out;
    }

    /** The customer pays on Razorpay's page: returns the payment id. A captured payment makes the Razorpay order "paid". */
    public function pay(string $orderId, string $status = 'captured', ?int $amount = null, string $currency = 'INR'): string
    {
        $id = 'pay_Fake' . str_pad((string) ++$this->seq, 10, '0', STR_PAD_LEFT);
        $this->payments[$id] = ['orderId' => $orderId, 'amount' => $amount ?? $this->orders[$orderId]['amount'], 'currency' => $currency, 'status' => $status];
        if ($status === 'captured') {
            $this->orders[$orderId]['status'] = 'paid';
        }
        return $id;
    }

    public static function signature(string $orderId, string $paymentId, string $secret): string
    {
        return hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
    }
}
