<?php
declare(strict_types=1);

use Pratyangi\Payments\RazorpayException;
use Pratyangi\Payments\RazorpayPort;

/** DEV ONLY: a Razorpay stand-in kept in a JSON file (php -S starts a new process per request). No network, no real key. */
final class DevFakeRazorpay implements RazorpayPort
{
    public const SECRET = 'dev-fake-secret-not-a-key';

    public function __construct(private string $file)
    {
    }

    /** @return array{orders:array<string,array{amount:int,status:string}>,payments:array<string,array{orderId:string,amount:int}>} */
    private function load(): array
    {
        $d = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;
        return is_array($d) ? $d + ['orders' => [], 'payments' => []] : ['orders' => [], 'payments' => []];
    }

    private function save(array $d): void
    {
        file_put_contents($this->file, json_encode($d), LOCK_EX);
    }

    public function createOrder(int $amountPaise, string $receipt, array $notes): array
    {
        $d = $this->load();
        $id = 'order_DevFake' . bin2hex(random_bytes(5));
        $d['orders'][$id] = ['amount' => $amountPaise, 'status' => 'created'];
        $this->save($d);
        return ['id' => $id, 'amountPaise' => $amountPaise, 'currency' => 'INR'];
    }

    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array
    {
        return ['id' => 'rfnd_DevFake' . substr(md5($idempotencyKey), 0, 10), 'amountPaise' => $amountPaise]; // dev only: nothing is stored
    }

    public function fetchRefunds(string $paymentId): array
    {
        return []; // dev only: nothing is stored
    }

    public function fetchOrder(string $orderId): array
    {
        $o = $this->load()['orders'][$orderId] ?? throw new RazorpayException('Razorpay refused the request (HTTP 400)', 'rejected');
        return ['id' => $orderId, 'amountPaise' => $o['amount'], 'currency' => 'INR', 'status' => $o['status']];
    }

    public function fetchPayment(string $paymentId): array
    {
        $p = $this->load()['payments'][$paymentId] ?? throw new RazorpayException('Razorpay refused the request (HTTP 400)', 'rejected');
        return ['id' => $paymentId, 'orderId' => $p['orderId'], 'amountPaise' => $p['amount'], 'currency' => 'INR', 'status' => 'captured'];
    }

    public function fetchOrderPayments(string $orderId): array
    {
        $out = [];
        foreach ($this->load()['payments'] as $id => $p) {
            if ($p['orderId'] === $orderId) {
                $out[] = ['id' => $id, 'orderId' => $orderId, 'amountPaise' => $p['amount'], 'currency' => 'INR', 'status' => 'captured'];
            }
        }
        return $out;
    }

    /** The customer "pays" the whole order at once. */
    public function pay(string $orderId): string
    {
        $d = $this->load();
        if (!isset($d['orders'][$orderId])) {
            return '';
        }
        $id = 'pay_DevFake' . bin2hex(random_bytes(5));
        $d['payments'][$id] = ['orderId' => $orderId, 'amount' => $d['orders'][$orderId]['amount']];
        $d['orders'][$orderId]['status'] = 'paid';
        $this->save($d);
        return $id;
    }
}
