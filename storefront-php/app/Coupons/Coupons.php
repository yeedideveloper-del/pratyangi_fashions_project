<?php
declare(strict_types=1);

namespace Pratyangi\Coupons;

use Pratyangi\Http\ApiException;
use Pratyangi\Support\Gst;

/**
 * SF34 coupons (sql/015_coupons.sql), only with COUPONS_ENABLED=true. Money is integer paise.
 * B2 (p9): quote() asks the ERP; the ERP checks again (row lock, limits) when the paid order is created. Local shop_coupons is no longer used.
 * Split: pro-rata by line value, the leftover paisa on the largest line; GST worked out again on each discounted line (agreed, waiting for the CA).
 */
final class Coupons
{
    private const BAD = 'This coupon code is not valid.';

    public function __construct(private ?\Pratyangi\Erp\ErpClient $erp)
    {
    }

    public static function normalize(mixed $code): ?string
    {
        $c = is_string($code) ? strtoupper(trim($code)) : '';
        return preg_match('/^[A-Z0-9_-]{3,30}$/D', $c) === 1 ? $c : null;
    }

    /**
     * Pro-rata split of $discount over the priced lines; each line gets discountPaise and its GST again on the discounted value.
     * @param list<array{sku:string,quantity:int,unitPricePaise:int,taxRateBp:int,taxPaise:int}> $lines
     * @return list<array<string,mixed>>
     */
    public static function split(array $lines, int $discount): array
    {
        $values = array_map(static fn (array $l): int => $l['unitPricePaise'] * $l['quantity'], $lines);
        $total = array_sum($values);
        $largest = $values === [] ? 0 : (int) array_search(max($values), $values, true);
        $given = 0;
        foreach ($lines as $i => $l) {
            $share = $total > 0 ? intdiv($discount * $values[$i], $total) : 0;
            $lines[$i]['discountPaise'] = $share;
            $given += $share;
        }
        if ($lines !== []) {
            $lines[$largest]['discountPaise'] += $discount - $given;
        }
        foreach ($lines as $i => $l) {
            $lines[$i]['taxPaise'] = Gst::inside($values[$i] - $l['discountPaise'], (int) $l['taxRateBp']);
        }
        return $lines;
    }

    /**
     * B2 (p9): the ERP owns the rules (min order, first order, limits, dates, gift stock); this only asks it. 422 on field "coupon" with the ERP reason.
     * @param list<array{sku:string,quantity:int}> $lines
     * @return array{id:int,code:string,discountPaise:int}
     */
    public function quote(array $lines, string $mobile, string $email, mixed $code, int $itemsPaise): array
    {
        $c = self::normalize($code) ?? throw new ApiException(422, self::BAD, "coupon");
        if ($this->erp === null) {
            throw new ApiException(422, "Offers are not available right now.", "coupon");
        }
        try {
            $q = $this->erp->quoteCoupon($c, $lines, $mobile, $email);
        } catch (\Pratyangi\Erp\ErpException|\Pratyangi\Erp\ErpNotConfiguredException) {
            throw new ApiException(422, "Offers are not available right now. Please try again.", "coupon");
        }
        if (!$q["ok"]) {
            throw new ApiException(422, (string) $q["reason"], "coupon");
        }
        // a free gift is 0 off here (the ERP adds the 0 line); never a free order: Razorpay needs at least 1 paisa
        return ["id" => 0, "code" => (string) $q["code"], "discountPaise" => max(0, min((int) $q["discountPaise"], $itemsPaise - 1))];
    }
}
