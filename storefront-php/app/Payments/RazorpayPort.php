<?php
declare(strict_types=1);

namespace Pratyangi\Payments;

/** What the shop asks of Razorpay. Implementations: HttpRazorpay (real API, test keys outside production) and a fake in the tests. */
interface RazorpayPort
{
    /**
     * @param array<string,string> $notes
     * @return array{id:string,amountPaise:int,currency:string}
     * @throws RazorpayException
     */
    public function createOrder(int $amountPaise, string $receipt, array $notes): array;

    /**
     * @return array{id:string,amountPaise:int,currency:string,status:string} status: created, attempted or paid
     * @throws RazorpayException
     */
    public function fetchOrder(string $orderId): array;

    /**
     * @return array{id:string,orderId:?string,amountPaise:int,currency:string,status:string,refundedPaise?:int} status: created, authorized, captured, refunded or failed;
     *         refundedPaise = Razorpay's amount_refunded (GOLIVE2: asked before every refund, so a lost answer never refunds twice)
     * @throws RazorpayException
     */
    public function fetchPayment(string $paymentId): array;

    /**
     * GOLIVE2: a full or partial refund of a captured payment (POST /v1/payments/{id}/refund, normal speed), with an idempotency key.
     * @return array{id:string,amountPaise:int}
     * @throws RazorpayException
     */
    public function refund(string $paymentId, int $amountPaise, string $idempotencyKey, array $notes): array;

    /**
     * GOLIVE3: the refunds already made on a payment (GET /v1/payments/{id}/refunds). Asked before every refund call: any refund = no new one.
     * @return list<array{id:string,amountPaise:int}>
     * @throws RazorpayException
     */
    public function fetchRefunds(string $paymentId): array;

    /**
     * SF4: every payment made against a Razorpay order (GET /v1/orders/{id}/payments), same shape as fetchPayment.
     * @return list<array{id:string,orderId:?string,amountPaise:int,currency:string,status:string}>
     * @throws RazorpayException
     */
    public function fetchOrderPayments(string $orderId): array;
}
