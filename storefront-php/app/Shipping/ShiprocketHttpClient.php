<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/**
 * p12: the real Shiprocket client (apiv2.shiprocket.in/v1/external). Login (email + password) gives a token valid 10 days; it is cached in one
 * file (0600) and fetched again after 9 days or on a 401. The password and token never go into an error text or a log.
 * Serviceability: pickup pincode -> delivery pincode, 1 kg, prepaid (cod=0). Create: "adhoc" order, 1 kg, 35 x 25 x 5 cm, pickup location by name.
 * Courier assignment and pickup are done by hand in the Shiprocket panel for now, so there is no waybill to track yet.
 */
final class ShiprocketHttpClient implements ShippingClient
{
    private const BASE = 'https://apiv2.shiprocket.in/v1/external';
    private const TOKEN_TTL = 9 * 86400; // Shiprocket's token lives 10 days; refresh a day early
    private const MAX_BODY_BYTES = 1000000;
    private const LOCK_SECONDS = 1800; // after a 400/401/403 login, no new login for 30 minutes
    public const PAUSED = "Shiprocket login is paused after a failed login.";

    /** @param \Closure():int $now */
    public function __construct(private string $email, private string $password, private string $pickupPin, private string $tokenFile, private \Closure $now,
        private int $timeoutSeconds = 10, private string $base = self::BASE, private ?\Closure $transport = null, private ?\Pratyangi\Support\Logger $logger = null)
    {
    }

    public function serviceability(string $pincode, float $weightKg = 0.5, bool $cod = false): array
    {
        if (preg_match('/^[1-9]\d{5}$/D', $pincode) !== 1) {
            return ['serviceable' => false, 'prepaid' => false, 'city' => null, 'state' => null, 'days' => null];
        }
        [$code, $json] = $this->call('GET', '/courier/serviceability/?' . http_build_query(['pickup_postcode' => $this->pickupPin, 'delivery_postcode' => $pincode, 'weight' => $weightKg, 'cod' => $cod ? 1 : 0])); // v54c: the order's weight, not 1 kg
        return self::parseServiceability($code, $json);
    }

    /** @param array<string,mixed> $json */
    public static function parseServiceability(int $code, array $json): array
    {
        $list = $json['data']['available_courier_companies'] ?? null;
        if ($code === 404 || (is_array($list) && $list === []) || (($json['status'] ?? null) === 404)) {
            return ['serviceable' => false, 'prepaid' => false, 'city' => null, 'state' => null, 'days' => null];
        }
        if (!is_array($list)) {
            throw new ShippingUnavailableException('Shiprocket sent an unreadable serviceability answer.');
        }
        $days = null;
        foreach ($list as $c) {
            $d = (int) ($c['estimated_delivery_days'] ?? 0);
            if ($d > 0 && ($days === null || $d < $days)) {
                $days = $d; // the fastest courier on offer
            }
        }
        $first = $list[0] ?? [];
        $str = static fn ($v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $zone = null; // v54: each courier entry carries "zone" ("z_a".."z_e"), "rate" (rupees) and "estimated_delivery_days"
        $couriers = [];
        foreach ($list as $c) {
            $zone ??= \Pratyangi\Shipping\Zones::fromShiprocket($c['zone'] ?? null);
            $couriers[] = ['name' => $str($c['courier_name'] ?? null), 'rate' => is_numeric($c['rate'] ?? null) ? (float) $c['rate'] : null, 'days' => (int) ($c['estimated_delivery_days'] ?? 0) ?: null];
        }
        return ['serviceable' => true, 'prepaid' => true, 'city' => $str($first['city'] ?? null), 'state' => $str($first['state'] ?? null), 'days' => $days, 'zone' => $zone, 'couriers' => $couriers];
    }

    public function createShipment(array $s): array
    {
        $body = [
            'order_id' => $s['orderNo'], 'order_date' => $s['orderDate'], 'pickup_location' => $s['pickupName'],
            'billing_customer_name' => $s['name'], 'billing_last_name' => '', 'billing_address' => $s['address'], 'billing_city' => $s['city'],
            'billing_pincode' => $s['pincode'], 'billing_state' => $s['state'], 'billing_country' => 'India', 'billing_email' => $s['email'], 'billing_phone' => $s['phone'],
            'shipping_is_billing' => true, 'payment_method' => ($s['cod'] ?? false) === true ? 'COD' : 'Prepaid', // COD-1: never Prepaid for a cash order
            'sub_total' => $s['subTotalPaise'] / 100, 'shipping_charges' => ($s['shippingPaise'] ?? 0) / 100,
            'order_items' => array_map(static fn (array $i): array => ['name' => $i['name'], 'sku' => $i['sku'], 'units' => $i['units'], 'selling_price' => $i['unitPaise'] / 100]
                + (($i['hsn'] ?? null) !== null ? ['hsn' => $i['hsn']] : []) + (($i['taxPercent'] ?? 0) > 0 ? ['tax' => $i['taxPercent']] : []), $s['items']), // v54g: HSN + GST %
            'length' => $s['length'] ?? 22, 'breadth' => $s['breadth'] ?? 18, 'height' => $s['height'] ?? 5, 'weight' => $s['weight'] ?? 0.5, // v54c: from the ERP settings
        ];
        $this->token(false); // log in first: a login timeout is not a maybe-created order
        try {
            [$code, $json] = $this->call('POST', '/orders/create/adhoc', (string) json_encode($body));
        } catch (ShippingUnavailableException $e) {
            if ($e->getMessage() === 'Shiprocket did not answer in time.') {
                throw new ShipmentMaybeBookedException('Shiprocket did not answer: the order may exist there.'); // sent, no answer: check the panel, never create twice
            }
            throw $e;
        }
        return self::parseCreate($code, $json);
    }

    /** @param array<string,mixed> $json @return array{orderId:string,shipmentId:string} */
    public static function parseCreate(int $code, array $json): array
    {
        $oid = (string) ($json['order_id'] ?? '');
        $sid = (string) ($json['shipment_id'] ?? '');
        if ($code >= 200 && $code < 300 && preg_match('/^\d{1,20}$/D', $oid) === 1 && preg_match('/^\d{1,20}$/D', $sid) === 1) {
            return ['orderId' => $oid, 'shipmentId' => $sid];
        }
        if ($code >= 200 && $code < 300) {
            throw new ShipmentMaybeBookedException('Shiprocket answered without order ids: check the panel.');
        }
        throw new ShippingUnavailableException('Shiprocket refused the order (HTTP ' . $code . ').');
    }

    /** shortcut: no tracking until couriers are assigned through the API; add GET /courier/track/shipment/{id} then */
    public function track(array $awbs): array
    {
        return [];
    }

    /** @return array{0:int,1:array<string,mixed>} HTTP status + JSON; 2xx and 4xx answers come back, 401 retries once with a fresh login */
    private function call(string $method, string $path, ?string $body = null): array
    {
        $r = $this->http($method, $path, $body, $this->token(false));
        if ($r[0] === 401) {
            $r = $this->http($method, $path, $body, $this->token(true));
        }
        if ($r[0] >= 500 || $r[0] === 401 || $r[0] === 429) {
            throw new ShippingUnavailableException('Shiprocket answered with HTTP ' . $r[0] . '.');
        }
        return $r;
    }

    private function token(bool $fresh): string
    {
        $now = ($this->now)();
        $c = !$fresh && is_file($this->tokenFile) ? json_decode((string) @file_get_contents($this->tokenFile), true) : null;
        if (is_array($c) && is_string($c['t'] ?? null) && ($c['at'] ?? 0) > $now - self::TOKEN_TTL) {
            return $c['t'];
        }
        $lock = $this->tokenFile . '.lock';
        if (is_file($lock) && (int) @file_get_contents($lock) > $now - self::LOCK_SECONDS) {
            throw new ShippingUnavailableException(self::PAUSED); // no Shiprocket call, no log
        }
        [$code, $json] = $this->http('POST', '/auth/login', (string) json_encode(['email' => $this->email, 'password' => $this->password]), null);
        $t = $json['token'] ?? null;
        if ($code !== 200 || !is_string($t) || $t === '') {
            if (in_array($code, [400, 401, 403], true)) {
                @file_put_contents($lock, (string) $now, LOCK_EX);
            }
            $this->logger?->channel('shipping')->warn('shiprocket login failed', ['provider' => 'shiprocket', 'endpoint' => 'auth/login', 'reason' => 'HTTP ' . $code]);
            throw new ShippingUnavailableException('Shiprocket login failed (HTTP ' . $code . ').');
        }
        if (!is_dir(dirname($this->tokenFile))) {
            @mkdir(dirname($this->tokenFile), 0700, true);
        }
        @file_put_contents($this->tokenFile, json_encode(['at' => $now, 't' => $t]), LOCK_EX);
        @chmod($this->tokenFile, 0600);
        @unlink($lock);
        return $t;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function http(string $method, string $path, ?string $body, ?string $token): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $path, $body, $token); // tests: a fake Shiprocket
        }
        $buffer = '';
        $ch = curl_init($this->base . $path);
        if ($ch === false) {
            throw new ShippingUnavailableException('The Shiprocket request could not be prepared.');
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $token !== null ? ['Authorization: Bearer ' . $token] : []),
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds, CURLOPT_TIMEOUT => $this->timeoutSeconds, CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($h, string $data) use (&$buffer): int {
                if (strlen($buffer) + strlen($data) > self::MAX_BODY_BYTES) {
                    return 0;
                }
                $buffer .= $data;
                return strlen($data);
            },
        ] + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        if ($ok === false) {
            throw new ShippingUnavailableException($errno === CURLE_OPERATION_TIMEDOUT && $code === 0 && $body !== null ? 'Shiprocket did not answer in time.' : 'Shiprocket could not be reached.');
        }
        $json = json_decode($buffer, true);
        if (!is_array($json)) {
            throw new ShippingUnavailableException('Shiprocket sent an unreadable answer (HTTP ' . $code . ').');
        }
        return [$code, $json];
    }
}
