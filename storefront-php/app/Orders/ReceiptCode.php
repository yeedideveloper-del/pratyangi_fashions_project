<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

/**
 * UI7b: the code of a payment-receipt link /i?<code> (also the {code} of the PF_INVOICE SMS, at most 30 characters).
 * "<order id>x<20 hex of an HMAC>": the id finds the order, the HMAC (keyed with a server secret) makes the code unguessable,
 * so the link works without signing in but only for whoever was given it.
 */
final class ReceiptCode
{
    public static function make(int $orderId, string $key): string
    {
        return $orderId . 'x' . self::mac($orderId, $key);
    }

    /** The order id when $code is a genuine code for it, else null (compared in constant time). */
    public static function check(string $code, string $key): ?int
    {
        if (preg_match('/^([1-9]\d{0,8})x([a-f0-9]{20})$/D', $code, $m) !== 1) {
            return null;
        }
        return hash_equals(self::mac((int) $m[1], $key), $m[2]) ? (int) $m[1] : null;
    }

    private static function mac(int $orderId, string $key): string
    {
        return substr(hash_hmac('sha256', 'receipt|' . $orderId, $key), 0, 20);
    }
}
