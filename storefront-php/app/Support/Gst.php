<?php
declare(strict_types=1);

namespace Pratyangi\Support;

/**
 * FIX3: prices INCLUDE GST. For one line (price x quantity, paise) at a rate in basis points (500 = 5%):
 * taxable = line x 100 / (100 + rate), rounded half up to paise; GST = line - taxable. Delivery in Telangana (state code 36) = CGST + SGST,
 * half each (SGST gets the odd paisa); any other state = IGST. Every figure is per line; an order's totals are the sums of its lines.
 * Same rule in public/assets/bag-page.js (gstInside / gstSplit).
 */
final class Gst
{
    public const HOME_STATE = 'Telangana';

    public static function inside(int $linePaise, int $rateBp): int
    {
        if ($rateBp <= 0 || $linePaise <= 0) {
            return 0;
        }
        $taxable = intdiv($linePaise * 10000 * 2 + (10000 + $rateBp), (10000 + $rateBp) * 2); // half up
        return $linePaise - $taxable;
    }

    public static function intraState(string $state): bool
    {
        return strcasecmp(trim($state), self::HOME_STATE) === 0;
    }

    /** @param list<int> $lineTaxes GST inside each line @return array{cgst:int,sgst:int,igst:int} */
    public static function split(array $lineTaxes, string $state): array
    {
        $out = ['cgst' => 0, 'sgst' => 0, 'igst' => 0];
        foreach ($lineTaxes as $t) {
            if (self::intraState($state)) {
                $out['cgst'] += intdiv($t, 2);
                $out['sgst'] += intdiv($t + 1, 2); // P5: the odd paisa goes to SGST
            } else {
                $out['igst'] += $t;
            }
        }
        return $out;
    }
}
