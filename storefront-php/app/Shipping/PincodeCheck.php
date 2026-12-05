<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

use Pratyangi\Support\Clock;
use Pratyangi\Support\Logger;

/**
 * DL1: "Do you deliver to this pincode?" Answers are cached for 24 hours in files under $cacheDir (one JSON file per pincode).
 * p12: Shiprocket not set, down or slow = status "unknown" with "Ships across India" (never cached, never blocks checkout); "no" blocks checkout.
 */
final class PincodeCheck
{
    public const CONFIRM_LATER = 'Ships across India';
    public const NOT_SERVICEABLE = "We can't deliver to this pincode yet";
    private const TTL = 86400;

    public function __construct(private ?ShippingClient $client, private string $cacheDir, private Clock $clock, private ?Logger $logger = null)
    {
    }

    /** @return array{pincode:string,status:string,message:string,city:?string,state:?string,days:?int} status: ok | no | unknown | invalid */
    /** @param float $weightKg v54c: the parcel weight asked of Shiprocket (weight per saree x sarees); another weight = its own 24 h cache entry */
    public function check(string $pincode, float $weightKg = 0.5): array
    {
        if (preg_match('/^[1-9]\d{5}$/D', $pincode) !== 1) {
            return self::answer($pincode, 'invalid', 'Enter a 6-digit pincode.');
        }
        $file = $this->cacheDir . '/pin_' . $pincode . ($weightKg === 0.5 ? '' : '_' . $weightKg) . '.json';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['at'] ?? 0) > $this->clock->now() - self::TTL && isset($cached['r']['serviceable'])) {
            $r = $cached['r']; // the courier's raw answer; the date is worked out fresh below
        } elseif ($this->client === null) {
            $this->logger?->channel('shipping')->warn('pincode check unavailable', ['provider' => 'shiprocket', 'endpoint' => 'none', 'reason' => 'SHIPROCKET_EMAIL/PASSWORD/PICKUP_PIN not set']);
            return $this->guess($pincode);
        } else {
            try {
                $r = $this->client->serviceability($pincode, $weightKg);
            } catch (ShippingUnavailableException $e) {
                $e->getMessage() === ShiprocketHttpClient::PAUSED || $this->logger?->channel('shipping')->warn('pincode check unavailable', ['provider' => 'shiprocket', 'endpoint' => 'courier/serviceability', 'reason' => $e->getMessage()]); // reason carries the HTTP status
                return $this->guess($pincode);
            }
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }
            @file_put_contents($file, json_encode(['at' => $this->clock->now(), 'r' => $r]), LOCK_EX);
        }
        $ok = $r['serviceable'] && $r['prepaid'];
        $zone = Zones::fromShiprocket($r['zone'] ?? null) ?? Zones::fromPincode($pincode); // v54: Shiprocket's zone, else the map (older cache entries have none)
        $days = $r['days'] !== null && $r['days'] > 0 && $r['days'] < 60 ? (int) $r['days'] : Zones::DAYS[$zone];
        $eta = Zones::deliveryDate((int) $this->clock->now(), $days); // Sundays skipped
        $msg = !$ok ? self::NOT_SERVICEABLE : 'Delivers to ' . $pincode . ' by ' . substr($eta, 5); // "21 Nov" (eta has the weekday)
        return self::answer($pincode, $ok ? 'ok' : 'no', $msg, $r['city'], $r['state'], $ok ? $days : null, $ok ? $eta : null, $ok ? $zone : null);
    }

    /** COD-1: true only when Shiprocket says a cash-collecting courier serves this pincode (cached 24 h like check()); not set, down or odd = false (no COD). */
    public function codOk(string $pincode, float $weightKg = 0.5): bool
    {
        if (preg_match('/^[1-9]\d{5}$/D', $pincode) !== 1 || $this->client === null) {
            return false;
        }
        $file = $this->cacheDir . '/pin_' . $pincode . '_cod_' . $weightKg . '.json';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['at'] ?? 0) > $this->clock->now() - self::TTL && is_bool($cached['ok'] ?? null)) {
            return $cached['ok'];
        }
        try {
            $ok = $this->client->serviceability($pincode, $weightKg, true)['serviceable'] === true;
        } catch (ShippingUnavailableException $e) {
            $this->logger?->channel('shipping')->warn('cod pincode check unavailable', ['provider' => 'shiprocket', 'reason' => $e->getMessage()]);
            return false;
        }
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        @file_put_contents($file, json_encode(['at' => $this->clock->now(), 'ok' => $ok]), LOCK_EX);
        return $ok;
    }

    /** v54: Shiprocket not set, slow (over 3 s) or down: the zone from the pincode map and its usual days; still "unknown" (never blocks checkout). */
    private function guess(string $pin): array
    {
        $zone = Zones::fromPincode($pin);
        return self::answer($pin, 'unknown', self::CONFIRM_LATER, null, null, Zones::DAYS[$zone], Zones::deliveryDate((int) $this->clock->now(), Zones::DAYS[$zone]), $zone);
    }

    /** @return array{pincode:string,status:string,message:string,city:?string,state:?string,days:?int,eta:?string,zone:?string} */
    private static function answer(string $pin, string $status, string $message, ?string $city = null, ?string $state = null, ?int $days = null, ?string $eta = null, ?string $zone = null): array
    {
        return ['pincode' => $pin, 'status' => $status, 'message' => $message, 'city' => $city, 'state' => $state, 'days' => $days, 'eta' => $eta, 'zone' => $zone];
    }
}
