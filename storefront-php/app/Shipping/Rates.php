<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/**
 * v54: the zone rates set in the ERP (Online Store > Shipping settings), cached 60 s in one file. ERP unreachable = the last good copy
 * (any age), never fetched = Zones::DEFAULT_RATES. $fetch returns the ERP's JSON (already checked by ErpClient) or throws; null = no ERP.
 */
final class Rates
{
    public const TTL = 60;

    private ?array $memo = null;
    private ?float $memoAt = null; // COD-1: when the ERP gave this copy (null = defaults)

    /** @param array|null $defaults when the ERP never answered (App: Zones::DEFAULT_RATES with FREE_SHIPPING_MIN from the config) */
    public function __construct(private ?\Closure $fetch, private string $file, private \Closure $now, private ?array $defaults = null)
    {
    }

    /** @return array{zones:array<string,array{0:int,1:int}>,freeAbovePaise:int,fallbackPaise:int,fallbackDays:string} */
    public function get(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $cached = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        $last = is_array($cached) && is_array($cached['r'] ?? null) ? self::clean($cached['r']) : null;
        $lastAt = $last === null ? null : (float) ($cached['at'] ?? 0);
        if ($last !== null && $lastAt > ($this->now)() - self::TTL) {
            $this->memoAt = $lastAt;
            return $this->memo = $last;
        }
        if ($this->fetch !== null) {
            try {
                $fresh = self::clean(($this->fetch)());
                if ($fresh !== null) {
                    if (!is_dir(dirname($this->file))) {
                        @mkdir(dirname($this->file), 0775, true);
                    }
                    @file_put_contents($this->file, json_encode(['at' => ($this->now)(), 'r' => $fresh]), LOCK_EX);
                    $this->memoAt = (float) ($this->now)();
                    return $this->memo = $fresh;
                }
            } catch (\Throwable) {
                // ERP down or a bad answer: the last good copy, else the defaults
            }
        }
        $this->memoAt = $lastAt;
        return $this->memo = $last ?? $this->defaults ?? Zones::DEFAULT_RATES;
    }

    /** COD-1: max seconds a copy may be old for COD (ERP down longer = no COD) */
    public const COD_MAX_AGE = 300;

    /** COD-1: {maxPaise, feePaise} when the ERP has COD on in a copy at most COD_MAX_AGE old; null = COD off (off, never fetched, ERP down too long). */
    public function cod(): ?array
    {
        $r = $this->get();
        return $this->memoAt !== null && $this->memoAt >= ($this->now)() - self::COD_MAX_AGE ? ($r['cod'] ?? null) : null;
    }

    /** The ERP answer in rupees ({zones:{A:{first,extra}..}, freeAbove, fallback, fallbackDays}) or a cached copy in paise => paise form; null if unusable. */
    public static function clean(mixed $r): ?array
    {
        if (!is_array($r) || !is_array($r['zones'] ?? null)) {
            return null;
        }
        $paise = isset($r['freeAbovePaise']); // our own cached form
        $money = static fn (mixed $v): ?int => is_numeric($v) && (float) $v >= 0 && (float) $v <= ($paise ? 10000000 : 100000) ? (int) round((float) $v * ($paise ? 1 : 100)) : null;
        $zones = [];
        foreach (['A', 'B', 'C', 'D', 'E'] as $z) {
            $row = $r['zones'][$z] ?? null;
            $first = $money($row[0] ?? $row['first'] ?? null);
            $extra = $money($row[1] ?? $row['extra'] ?? null);
            if ($first === null || $extra === null) {
                return null;
            }
            $zones[$z] = [$first, $extra];
        }
        $free = $money($r['freeAbovePaise'] ?? $r['freeAbove'] ?? null);
        $fallback = $money($r['fallbackPaise'] ?? $r['fallback'] ?? null);
        $days = is_string($r['fallbackDays'] ?? null) && preg_match('/^[0-9][0-9 \-a-z]{0,18}$/', $r['fallbackDays']) === 1 ? $r['fallbackDays'] : '5-7 days';
        // v54c: the parcel; missing (an older ERP / cache) or odd = 0.5 kg and 35 x 25 x 5 cm
        $w = $r['weightKg'] ?? null;
        $weight = is_numeric($w) && (float) $w >= 0.05 && (float) $w <= 30 ? (float) $w : 0.5;
        $box = array_map(static fn (mixed $v): ?float => is_numeric($v) && (float) $v >= 1 && (float) $v <= 200 ? (float) $v : null, array_values((array) ($r['box'] ?? [])));
        $box = count($box) === 3 && !in_array(null, $box, true) ? $box : [22.0, 18.0, 5.0];
        // COD-1: the ERP form {enabled, maxOrder, feeEnabled, fee} (rupees) or our cached {maxPaise, feePaise}; anything odd = COD off (null)
        $c = is_array($r['cod'] ?? null) ? $r['cod'] : null;
        $cod = null;
        if ($c !== null && isset($c['maxPaise'])) {
            $cod = is_int($c['maxPaise']) && $c['maxPaise'] > 0 && is_int($c['feePaise'] ?? null) && $c['feePaise'] >= 0 ? ['maxPaise' => $c['maxPaise'], 'feePaise' => $c['feePaise']] : null;
        } elseif ($c !== null && ($c['enabled'] ?? null) === true && is_numeric($c['maxOrder'] ?? null) && (float) $c['maxOrder'] > 0 && is_numeric($c['fee'] ?? null) && (float) $c['fee'] >= 0 && (float) $c['fee'] <= 1000) {
            $cod = ['maxPaise' => (int) round((float) $c['maxOrder'] * 100), 'feePaise' => ($c['feeEnabled'] ?? null) === true ? (int) round((float) $c['fee'] * 100) : 0];
        }
        return $free === null || $fallback === null ? null : ['zones' => $zones, 'freeAbovePaise' => $free, 'fallbackPaise' => $fallback, 'fallbackDays' => $days, 'weightKg' => $weight, 'box' => $box, 'cod' => $cod];
    }
}
