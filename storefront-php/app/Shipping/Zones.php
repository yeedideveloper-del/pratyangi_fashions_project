<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/**
 * v54: delivery zone per pincode (pickup 500081, Hyderabad) and the delivery charge. One rule for the bag, checkout and payment start
 * (bag-page.js does the same sum with the numbers the pincode API returns). Money in paise.
 */
final class Zones
{
    /** Used when the ERP has never answered (ERP Online Store > Shipping settings holds the real ones). [first saree, each extra] in paise. */
    public const DEFAULT_RATES = ['zones' => ['A' => [9000, 5000], 'B' => [9000, 6000], 'C' => [10000, 6500], 'D' => [11000, 7000], 'E' => [14000, 10000]],
        'freeAbovePaise' => 200000, 'fallbackPaise' => 11000, 'fallbackDays' => '5-7 days', 'weightKg' => 0.5, 'box' => [22.0, 18.0, 5.0]];
    /** Days to deliver when Shiprocket gives none. */
    public const DAYS = ['A' => 2, 'B' => 3, 'C' => 4, 'D' => 5, 'E' => 7];

    /** Shiprocket's "z_a".."z_e" (or "A".."E") => "A".."E"; anything else null. */
    public static function fromShiprocket(mixed $z): ?string
    {
        return is_string($z) && preg_match('/^(?:z_)?([a-e])$/i', trim($z), $m) === 1 ? strtoupper($m[1]) : null;
    }

    /** The fallback map when Shiprocket has no zone: Hyderabad 500 = A, rest of Telangana = B, metros = C, North-East / J&K / islands = E, rest = D. */
    public static function fromPincode(string $pin): string
    {
        $p3 = (int) substr($pin, 0, 3);
        return match (true) {
            $p3 === 500 => 'A',
            $p3 >= 501 && $p3 <= 509 => 'B', // Telangana pincodes run 500-509
            in_array($p3, [110, 400, 600, 700, 560], true) => 'C',
            $p3 === 744 || in_array(intdiv($p3, 10), [78, 79, 18, 19], true) => 'E',
            default => 'D',
        };
    }

    /**
     * The charge for $qty sarees worth $goodsPaise (after coupon) to $zone: first + extra x (qty - 1); free at or above freeAbovePaise.
     * An unknown zone uses the fallback charge for the first saree and nothing for extras.
     * @param array{zones:array<string,array{0:int,1:int}>,freeAbovePaise:int,fallbackPaise:int} $rates
     */
    public static function chargePaise(array $rates, ?string $zone, int $qty, int $goodsPaise): int
    {
        if ($qty < 1 || ($rates['freeAbovePaise'] > 0 && $goodsPaise >= $rates['freeAbovePaise'])) {
            return 0;
        }
        [$first, $extra] = $rates['zones'][(string) $zone] ?? [$rates['fallbackPaise'], 0];
        return $first + $extra * ($qty - 1);
    }

    /**
     * The parcel Shiprocket quotes and bills: weight per saree x sarees (at least 0.5 kg), the box from the ERP settings (cm).
     * @return array{weight:float,length:float,breadth:float,height:float}
     */
    public static function parcel(array $rates, int $qty): array
    {
        [$l, $b, $h] = $rates['box'] ?? self::DEFAULT_RATES['box'];
        return ['weight' => max(0.5, round((float) ($rates['weightKg'] ?? 0.5) * max(1, $qty), 3)), 'length' => (float) $l, 'breadth' => (float) $b, 'height' => (float) $h];
    }

    /** $days working days after $now (IST), Sundays skipped. @return string e.g. "Sat, 22 Nov" */
    public static function deliveryDate(int $now, int $days): string
    {
        $t = $now + 19800; // IST
        for ($left = max(1, $days); $left > 0;) {
            $t += 86400;
            if (gmdate('w', $t) !== '0') {
                $left--;
            }
        }
        return gmdate('D, j M', $t);
    }
}
