<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

/**
 * P4: GST tax invoice numbers for online orders, PFO/<FY>/<5 digits> (FY = April to March in India time, "26-27").
 * assign() is once per order (unique order_id) and never reuses a number (the series row is locked while the next is taken).
 * Prices include GST: taxable = gross x 100 / (100 + rate); in Telangana (state code 36) the tax is CGST + SGST (odd paisa to SGST), else IGST.
 */
final class Invoice
{
    public const STATE_CODE = '36';

    /** "26-27" for a moment in India time (UTC+5:30, no daylight saving). */
    public static function fy(float $unixSeconds): string
    {
        $ist = (int) $unixSeconds + 19800;
        $y = (int) gmdate('Y', $ist);
        $start = (int) gmdate('n', $ist) >= 4 ? $y : $y - 1;
        return sprintf('%02d-%02d', $start % 100, ($start + 1) % 100);
    }

    /** The order's invoice number, given now if it has none. @return array{no:string,issuedAt:string} */
    public static function assign(\PDO $pdo, int $orderId, float $now): array
    {
        $have = self::find($pdo, $orderId);
        if ($have !== null) {
            return $have;
        }
        $fy = self::fy($now);
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('INSERT IGNORE INTO shop_invoice_series (fy, last_no) VALUES (?, 0)')->execute([$fy]);
            $st = $pdo->prepare('SELECT last_no FROM shop_invoice_series WHERE fy = ? FOR UPDATE');
            $st->execute([$fy]);
            $next = (int) $st->fetchColumn() + 1;
            $no = sprintf('PFO/%s/%05d', $fy, $next);
            $at = gmdate('Y-m-d H:i:s', (int) $now) . '.000';
            $ins = $pdo->prepare('INSERT IGNORE INTO shop_invoices (order_id, invoice_no, issued_at) VALUES (?, ?, ?)');
            $ins->execute([$orderId, $no, $at]);
            if ($ins->rowCount() === 1) { // another request may have numbered this order first: then the series is not moved
                $pdo->prepare('UPDATE shop_invoice_series SET last_no = ? WHERE fy = ?')->execute([$next, $fy]);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return self::find($pdo, $orderId) ?? throw new \RuntimeException('invoice not stored');
    }

    /** @return array{no:string,issuedAt:string}|null */
    public static function find(\PDO $pdo, int $orderId): ?array
    {
        $st = $pdo->prepare('SELECT invoice_no, issued_at FROM shop_invoices WHERE order_id = ?');
        $st->execute([$orderId]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        return $r === false ? null : ['no' => (string) $r['invoice_no'], 'issuedAt' => (string) $r['issued_at']];
    }

    /** GST inside a price. @return array{taxable:int,cgst:int,sgst:int,igst:int} paise */
    public static function split(int $grossPaise, int $ratePercent, bool $intraState): array
    {
        return self::fromTax($grossPaise, \Pratyangi\Support\Gst::inside($grossPaise, $ratePercent * 100), $intraState);
    }

    /** Same split from the GST already stored on an order line. @return array{taxable:int,cgst:int,sgst:int,igst:int} */
    public static function fromTax(int $grossPaise, int $taxPaise, bool $intraState): array
    {
        $s = \Pratyangi\Support\Gst::split([$taxPaise], $intraState ? \Pratyangi\Support\Gst::HOME_STATE : ''); // P5: the one shared split
        return ['taxable' => $grossPaise - $taxPaise] + $s;
    }

    public static function intraState(string $shipState): bool
    {
        return strcasecmp(trim($shipState), 'Telangana') === 0;
    }

    /** "Rupees One Thousand Two Hundred and Paise Fifty Only" (Indian grouping). */
    public static function words(int $paise): string
    {
        $r = intdiv($paise, 100);
        $p = $paise % 100;
        return 'Rupees ' . ($r === 0 ? 'Zero' : self::num($r)) . ($p > 0 ? ' and Paise ' . self::num($p) : '') . ' Only';
    }

    private static function num(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = static fn (int $x): string => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
        $out = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$unit, $name]) {
            if ($n >= $unit) {
                $out[] = ($unit === 10000000 ? self::num(intdiv($n, $unit)) : $two(intdiv($n, $unit))) . ' ' . $name;
                $n %= $unit;
            }
        }
        if ($n > 0) {
            $out[] = $two($n);
        }
        return implode(' ', $out);
    }
}
