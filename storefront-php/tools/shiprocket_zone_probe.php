<?php
declare(strict_types=1);

// v54: staging check of Shiprocket's serviceability answer for one or more pincodes (pickup = SHIPROCKET_PICKUP_PIN, prepaid).
// v54c: weight = weight per saree (ERP Shipping settings) x --qty (default 1), at least 0.5 kg: the same weight checkout and order create use.
// Prints pincode / city / state / zone / courier / rate / days only; never a key, token or password. CLI only.
// Run: php tools/shiprocket_zone_probe.php [--qty=3] 500072 110001 795001
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

use Pratyangi\Shipping\ShiprocketHttpClient;
use Pratyangi\Shipping\Zones;

$qty = 1;
$pins = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--qty=([1-9]\d?)$/', $a, $m) === 1) { $qty = (int) $m[1]; } else { $pins[] = $a; }
}
if ($pins === []) {
    exit("usage: php tools/shiprocket_zone_probe.php <pincode> [<pincode> ...]\n");
}
$config = Pratyangi\Config::load();
$login = $config->shiprocketLogin();
if ($login === null || $config->shiprocketPickupPin === '') {
    exit("Shiprocket is not set (SHIPROCKET_EMAIL / PASSWORD / PICKUP_PIN): every pincode would use the zone map.\n");
}
$parcel = Zones::parcel(Pratyangi\App::create($config)->shippingRates()->get(), $qty); // ERP down = 0.5 kg per saree, 35 x 25 x 5
printf("qty %d = %.3f kg, box %s x %s x %s cm\n", $qty, $parcel['weight'], $parcel['length'], $parcel['breadth'], $parcel['height']);
$client = new ShiprocketHttpClient($login[0], $login[1], $config->shiprocketPickupPin, $config->catalogCacheDir . '/shiprocket_token.json', static fn (): int => time(), 10);
foreach ($pins as $pin) {
    try {
        $r = $client->serviceability((string) $pin, $parcel['weight']);
    } catch (Throwable $e) {
        echo "$pin  ERROR " . get_class($e) . "\n"; // the class only: a message could carry a response body
        continue;
    }
    if (!$r['serviceable']) {
        echo "$pin  not serviceable  (map zone " . Zones::fromPincode((string) $pin) . ")\n";
        continue;
    }
    printf("%s  %s, %s  zone=%s (map %s)  fastest=%s days\n", $pin, $r['city'] ?? '-', $r['state'] ?? '-', $r['zone'] ?? 'none', Zones::fromPincode((string) $pin), $r['days'] ?? '-');
    foreach ($r['couriers'] ?? [] as $c) {
        printf("    %-32s rate=%s  days=%s\n", mb_substr((string) ($c['name'] ?? '-'), 0, 32), $c['rate'] === null ? '-' : number_format($c['rate'], 2), $c['days'] ?? '-');
    }
}
