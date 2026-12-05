<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

use Pratyangi\Support\Clock;
use Pratyangi\Support\Logger;

/**
 * FIX2: "Use my location" and pincode -> city/state through OpenStreetMap Nominatim (usage policy: an identifying User-Agent,
 * at most 1 request a second for the whole site, results cached). Coordinates are never stored or logged: a reverse answer is cached
 * under an HMAC of the rounded position (needs OTP_PEPPER; without it reverse answers are not cached), a pincode answer under the pincode.
 */
final class Geocoder
{
    public const ATTRIBUTION = '© OpenStreetMap contributors';
    public const USER_AGENT = 'PratyangiFashions-Shop/1.0 (+https://pratyangi.com; itsupport@pratyangi.com)';
    private const BASE = 'https://nominatim.openstreetmap.org';
    private const TTL = 86400;

    /** @param null|\Closure(string):?string $fetch GET a URL, the body or null (tests pass a fake; the default is curl) */
    public function __construct(private string $cacheDir, private Clock $clock, private ?string $pepper, private ?Logger $logger = null, private ?\Closure $fetch = null)
    {
    }

    /** @return array{street:string,city:string,state:string,pincode:string}|null null = no usable answer */
    public function reverse(float $lat, float $lon): ?array
    {
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            return null;
        }
        $key = $this->pepper === null ? null : 'rev_' . hash_hmac('sha256', sprintf('%.4f,%.4f', $lat, $lon), $this->pepper);
        return $this->cached($key, function () use ($lat, $lon): ?array {
            $j = $this->get('/reverse?format=jsonv2&addressdetails=1&zoom=18&lat=' . sprintf('%.6f', $lat) . '&lon=' . sprintf('%.6f', $lon));
            $a = is_array($j['address'] ?? null) ? $j['address'] : null;
            if ($a === null || ($a['country_code'] ?? '') !== 'in') {
                return null;
            }
            $street = implode(', ', array_values(array_unique(array_filter(array_map(static fn (string $k): string => trim((string) ($a[$k] ?? '')),
                ['road', 'neighbourhood', 'suburb', 'quarter', 'village'])))));
            $pin = preg_replace('/\s+/', '', (string) ($a['postcode'] ?? ''));
            return ['street' => mb_substr($street, 0, 160), 'city' => mb_substr(self::city($a), 0, 60), 'state' => (string) ($a['state'] ?? ''),
                'pincode' => preg_match('/^[1-9]\d{5}$/D', (string) $pin) === 1 ? (string) $pin : ''];
        });
    }

    /** @return array{city:string,state:string}|null */
    public function pincode(string $pin): ?array
    {
        if (preg_match('/^[1-9]\d{5}$/D', $pin) !== 1) {
            return null;
        }
        return $this->cached('pin_' . $pin, function () use ($pin): ?array {
            $j = $this->get('/search?format=jsonv2&addressdetails=1&limit=1&countrycodes=in&postalcode=' . $pin);
            $a = is_array($j[0]['address'] ?? null) ? $j[0]['address'] : null;
            return $a === null || ($a['state'] ?? '') === '' ? null : ['city' => mb_substr(self::city($a), 0, 60), 'state' => (string) $a['state']];
        });
    }

    /** @param array<string,mixed> $a */
    private static function city(array $a): string
    {
        foreach (['city', 'town', 'municipality', 'city_district', 'state_district', 'county'] as $k) {
            if (trim((string) ($a[$k] ?? '')) !== '') {
                return trim((string) $a[$k]);
            }
        }
        return '';
    }

    private function cached(?string $key, \Closure $load): ?array
    {
        $file = $key === null ? null : $this->cacheDir . '/' . $key . '.json';
        if ($file !== null && is_file($file)) {
            $c = json_decode((string) @file_get_contents($file), true);
            if (is_array($c) && ($c['at'] ?? 0) > $this->clock->now() - self::TTL && array_key_exists('r', $c)) {
                return $c['r'];
            }
        }
        $r = $load();
        if ($file !== null && $r !== null) {
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }
            @file_put_contents($file, json_encode(['at' => $this->clock->now(), 'r' => $r]), LOCK_EX);
        }
        return $r;
    }

    /** One Nominatim call, at least 1 second after the previous one from this site (a lock file holds the last call time). */
    private function get(string $path): mixed
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $lock = @fopen($this->cacheDir . '/.nominatim.lock', 'c+');
        try {
            if ($lock !== false && flock($lock, LOCK_EX)) {
                $last = (float) stream_get_contents($lock);
                $wait = $last + 1.0 - microtime(true);
                if ($wait > 0) {
                    usleep((int) min(1e6, $wait * 1e6));
                }
                ftruncate($lock, 0);
                rewind($lock);
                fwrite($lock, (string) microtime(true));
                fflush($lock);
            }
            $body = ($this->fetch ?? self::curl(...))(self::BASE . $path);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        if ($body === null) {
            $this->logger?->channel('app')->warn('address lookup unavailable'); // no position, no pincode in the log
            return null;
        }
        return json_decode($body, true);
    }

    private static function curl(string $url): ?string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6, CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['User-Agent: ' . self::USER_AGENT, 'Accept: application/json', 'Accept-Language: en']]);
        $body = curl_exec($ch);
        $ok = is_string($body) && (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && strlen($body) < 200000;
        unset($ch);
        return $ok ? $body : null;
    }
}
