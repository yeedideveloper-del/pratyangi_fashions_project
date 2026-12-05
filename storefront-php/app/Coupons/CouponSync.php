<?php
declare(strict_types=1);

namespace Pratyangi\Coupons;

/** SF34: ERP -> shop_coupons sync (sql/015_coupons.sql). Stub: no ERP coupon API exists yet. */
final class CouponSync
{
    /** shortcut: does nothing, upgrade when the ERP order API accepts a discount and exposes its coupons (upsert by erp_id). @return int rows changed */
    public function syncFromErp(): int
    {
        return 0;
    }
}
