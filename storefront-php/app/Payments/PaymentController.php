<?php
declare(strict_types=1);

namespace Pratyangi\Payments;

use Pratyangi\Auth\NumberVerification;
use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Orders\OrderProblem;

/** GET /payments/config, POST /payments/razorpay/order and /verify (docs/API_CONTRACT.md 2.6). Every answer, errors included, is no-store (set in App). */
final class PaymentController
{
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/D';

    /**
     * @param \Closure():PaymentService $service built only when a route needs it
     */
    public function __construct(
        private bool $paymentsEnabled,
        private bool $checkoutEnabled,
        private bool $smsEnabled,
        private ?string $mode,
        private \Closure $service,
        private string $orderOtp = 'off',
        /** @var \Closure(int,int):string|null customer id, address id -> that address's phone */
        private ?\Closure $addressPhone = null,
        private ?\Closure $numbers = null,
        private ?string $webhookSecret = null, // SF4: RAZORPAY_WEBHOOK_SECRET; null = every webhook call is refused
    ) {
    }

    /**
     * SF4: POST /payments/razorpay/webhook (no session, no origin check: Razorpay calls it). A missing secret = 503, a bad or missing
     * signature = 400 (nothing is done); otherwise 200 whatever the event says, so Razorpay stops retrying an event we have handled or ignore.
     */
    public function webhook(Request $request, Context $context): Response
    {
        if ($this->webhookSecret === null || $this->webhookSecret === '') {
            throw new ApiException(503, 'Webhook is not configured.', null, null, 'webhook-disabled');
        }
        if (!PaymentService::webhookSignatureOk($request->rawBody, $request->header('x-razorpay-signature'), $this->webhookSecret)) {
            throw new ApiException(400, 'Invalid signature.', null, null, 'webhook-signature');
        }
        $event = json_decode($request->rawBody, true);
        $outcome = is_array($event) ? (($this->service)()->webhook($event)) : 'ignored';
        return Response::json(['ok' => true, 'outcome' => $outcome]);
    }

    public function config(Request $request, Context $context): Response
    {
        $on = $this->paymentsEnabled && $this->checkoutEnabled; // ERP1: no ERP order key = orders closed = payment not offered
        return Response::json(['enabled' => $on, 'mode' => $on ? $this->mode : null]);
    }

    public function start(Request $request, Context $context): Response
    {
        $this->requirePayments();
        // the switch is OFF unless CHECKOUT_ENABLED=true: nothing is validated, saved or sent anywhere
        if (!$this->checkoutEnabled) {
            throw OrderProblem::disabled('checkout-disabled', 'Online ordering is not open yet. Please check back soon.');
        }
        $key = $request->header('idempotency-key') ?? '';
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new ApiException(422, 'This checkout attempt could not be identified. Please reload the page and try again.');
        }
        $body = self::startBody($request->jsonBody());
        $customer = $context->customer() ?? throw ApiException::unauthorized();
        // P1: no email / profile-mobile gate. The delivery number needs a code the first time this account uses it (SMS on); ORDER_OTP=always still asks every time
        $otpMode = $this->orderOtp === 'always' ? 'always' : 'new_number';
        if ($this->numbers !== null && $this->addressPhone !== null && NumberVerification::required($otpMode, $this->smsEnabled, 'online')) {
            try {
                $numbers = ($this->numbers)();
            } catch (ApiException $e) { // no SMS gateway/pepper: no code can be sent, so none can be asked for (same as SMS off)
                $numbers = null;
            }
            $phone = ($this->addressPhone)((int) $customer['id'], $body['addressId']);
            if ($phone === null) { // gift address (p20 A3): the receiver's number gets no code, the buyer's own contact must be proved
                if ($numbers !== null && !$numbers->buyerVerified((int) $customer['id'])) {
                    throw new ApiException(422, \Pratyangi\Address\AddressController::GIFT_NEEDS_VERIFIED, 'isGift', null, 'verify-first');
                }
            } else {
                $numbers?->assertForOrder($otpMode, $this->smsEnabled, (int) $customer['id'], $phone, 'online');
            }
        }
        // SF4: an account without an email may give one for this order's email only (stored on the order, never on the account)
        $receipt = null;
        $given = $request->jsonBody()['receiptEmail'] ?? null;
        if (($customer['email'] ?? null) === null && is_string($given) && trim($given) !== '') {
            [$receipt, $error] = \Pratyangi\Auth\Validator::email($given);
            if ($error !== null) {
                throw ApiException::validation(['receiptEmail' => $error]);
            }
        }
        $result = ($this->service)()->start((int) $customer['id'], $key, $body['addressId'], $body['lines'], $receipt, $request->jsonBody()['coupon'] ?? null, (string) ($customer['email'] ?? $receipt ?? ''), is_int($request->jsonBody()['shippingPaise'] ?? null) ? $request->jsonBody()['shippingPaise'] : null); // v54: the charge the page showed
        return Response::json(['order' => $result['order']->toDto(), 'razorpay' => $result['razorpay']], $result['replay'] ? 200 : 201);
    }

    /** COD-1: shop switch COD_ENABLED; fn(): ?array the ERP's COD settings (Rates::cod); fn(string pin, int sarees): bool the courier takes COD there */
    public bool $codEnabled = false;
    public ?\Closure $codSettings = null;
    public ?\Closure $codPinOk = null;

    /**
     * COD-1: POST /orders/cod {addressId, lines, coupon?, shippingPaise?, codFeePaise?} + Idempotency-Key. Every COD order needs a fresh code
     * sent to the delivery mobile (PF_OTP_V2 via /numbers/otp/*; 422 otp-required until then); the proof is used up once the order exists.
     * SMS off = no COD (no proof possible). A gift address = no COD. 201 {order} or 200 for a repeat.
     */
    public function startCod(Request $request, Context $context): Response
    {
        $this->requirePayments();
        if (!$this->checkoutEnabled || !$this->codEnabled || !$this->smsEnabled || $this->numbers === null || $this->addressPhone === null || $this->codSettings === null || $this->codPinOk === null) {
            throw OrderProblem::disabled('cod-off', 'Cash on delivery is not available right now. Please pay online.');
        }
        $key = $request->header('idempotency-key') ?? '';
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new ApiException(422, 'This checkout attempt could not be identified. Please reload the page and try again.');
        }
        $body = self::startBody($request->jsonBody());
        $customer = $context->customer() ?? throw ApiException::unauthorized();
        $phone = ($this->addressPhone)((int) $customer['id'], $body['addressId']);
        if ($phone === null) { // gift address
            PaymentService::assertMethodAllowed('COD', true);
        }
        try {
            $numbers = ($this->numbers)();
        } catch (ApiException) { // no SMS gateway / pepper: no code can be sent, so no COD
            throw OrderProblem::disabled('cod-off', 'Cash on delivery is not available right now. Please pay online.');
        }
        $existing = null;
        if ($phone !== '') { // '' = not this customer's address: the service answers that
            try {
                $numbers->assertForOrder('cod', true, (int) $customer['id'], (string) $phone, 'cod');
            } catch (ApiException $e) {
                $existing = $e; // a repeat of an order already placed needs no new code: the service decides with the key below
            }
        }
        $receipt = null;
        $given = $request->jsonBody()['receiptEmail'] ?? null;
        if (($customer['email'] ?? null) === null && is_string($given) && trim($given) !== '') {
            [$receipt, $error] = \Pratyangi\Auth\Validator::email($given);
            if ($error !== null) {
                throw ApiException::validation(['receiptEmail' => $error]);
            }
        }
        $service = ($this->service)();
        if ($existing !== null && !$service->hasOrderForKey((int) $customer['id'], $key)) {
            throw $existing; // no code yet for this new COD order
        }
        $b = $request->jsonBody();
        $result = $service->startCod((int) $customer['id'], $key, $body['addressId'], $body['lines'], ($this->codSettings)(), $this->codPinOk, $receipt, $b['coupon'] ?? null,
            (string) ($customer['email'] ?? $receipt ?? ''), is_int($b['shippingPaise'] ?? null) ? $b['shippingPaise'] : null, is_int($b['codFeePaise'] ?? null) ? $b['codFeePaise'] : null);
        if (!$result['replay'] && $phone !== '' && $phone !== null) {
            $numbers->assertForOrder('cod', true, (int) $customer['id'], (string) $phone, 'cod', true); // the code is used up: the next COD order asks again
        }
        return Response::json(['order' => $result['order']->toDto()], $result['replay'] ? 200 : 201);
    }

    public function verify(Request $request, Context $context): Response
    {
        $this->requirePayments();
        $input = self::verifyBody($request->jsonBody());
        $customer = $context->customer() ?? throw ApiException::unauthorized();
        $result = ($this->service)()->verify((int) $customer['id'], $input);
        return Response::json(['order' => $result['order']->toDto(), 'outcome' => $result['outcome']], $result['outcome'] === 'pending' ? 202 : 200);
    }

    /** SF3: POST /payments/razorpay/failed {razorpay_order_id, razorpay_payment_id}: always 204; the server checks with Razorpay itself. */
    public function failed(Request $request, Context $context): Response
    {
        $this->requirePayments();
        $customer = $context->customer() ?? throw ApiException::unauthorized();
        $b = $request->jsonBody();
        $orderId = is_array($b) && is_string($b['razorpay_order_id'] ?? null) ? $b['razorpay_order_id'] : '';
        $paymentId = is_array($b) && is_string($b['razorpay_payment_id'] ?? null) ? $b['razorpay_payment_id'] : '';
        if (preg_match('/^order_[A-Za-z0-9]{6,40}$/D', $orderId) === 1 && preg_match('/^pay_[A-Za-z0-9]{10,30}$/D', $paymentId) === 1) {
            ($this->service)()->reportFailed((int) $customer['id'], $orderId, $paymentId);
        }
        return Response::noContent();
    }

    private function requirePayments(): void
    {
        if (!$this->paymentsEnabled) {
            throw OrderProblem::disabled('payments-disabled', 'Online payment is not open yet. Please try again later.');
        }
    }

    /**
     * @param array<mixed> $body
     * @return array{addressId:int,lines:list<array{sku:string,quantity:int}>}
     */
    private static function startBody(array $body): array
    {
        $errors = [];
        $addr = $body['addressId'] ?? null;
        if (is_string($addr) && preg_match('/^\s*\d{1,9}\s*$/D', $addr) === 1) {
            $addr = (int) trim($addr);
        }
        if (!is_int($addr) || $addr < 1 || $addr > 999999999) {
            $errors['addressId'] = 'Choose a delivery address.';
        }
        $lines = [];
        $raw = $body['lines'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            $errors['lines'] = 'Invalid input: expected array, received ' . ($raw === null ? 'undefined' : get_debug_type($raw));
        } elseif ($raw === []) {
            $errors['lines'] = 'Your bag is empty.';
        } elseif (count($raw) > 20) {
            $errors['lines'] = 'An order can have at most 20 different items.';
        } else {
            foreach ($raw as $line) {
                $sku = is_array($line) && is_string($line['sku'] ?? null) ? trim($line['sku']) : null;
                $qty = is_array($line) ? ($line['quantity'] ?? null) : null;
                if ($sku === null || $sku === '' || mb_strlen($sku) > 60) {
                    $errors['lines'] ??= 'Too small: expected string to have >=1 characters';
                } elseif (!is_int($qty) && !(is_float($qty) && $qty == floor($qty))) {
                    $errors['lines'] ??= 'Invalid input: expected number, received ' . ($qty === null ? 'undefined' : get_debug_type($qty));
                } elseif ($qty < 1) {
                    $errors['lines'] ??= 'Too small: expected number to be >=1';
                } elseif ($qty > 10) {
                    $errors['lines'] ??= 'Too big: expected number to be <=10';
                } else {
                    $lines[] = ['sku' => $sku, 'quantity' => (int) $qty];
                }
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return ['addressId' => $addr, 'lines' => $lines];
    }

    /**
     * The three values Razorpay's checkout hands the page, and nothing else (a strict body: an extra key is refused).
     * @param array<mixed> $body
     * @return array{orderId:string,paymentId:string,signature:string}
     */
    private static function verifyBody(array $body): array
    {
        $patterns = [
            'razorpay_order_id' => '/^order_[A-Za-z0-9]{10,30}$/D',
            'razorpay_payment_id' => '/^pay_[A-Za-z0-9]{10,30}$/D',
            'razorpay_signature' => '/^[a-f0-9]{64}$/D',
        ];
        $errors = [];
        foreach ($patterns as $name => $pattern) {
            $value = $body[$name] ?? null;
            if (!is_string($value)) {
                $errors[$name] = 'Invalid input: expected string, received ' . ($value === null ? 'undefined' : get_debug_type($value));
            } elseif (preg_match($pattern, $value) !== 1) {
                $errors[$name] = 'The payment details could not be read.';
            }
        }
        foreach (array_keys($body) as $name) {
            if (!isset($patterns[$name])) {
                $errors['form'] ??= 'Unrecognized key: "' . $name . '"';
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return ['orderId' => $body['razorpay_order_id'], 'paymentId' => $body['razorpay_payment_id'], 'signature' => $body['razorpay_signature']];
    }
}
