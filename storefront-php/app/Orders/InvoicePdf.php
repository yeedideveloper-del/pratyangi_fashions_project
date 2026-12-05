<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Views\ShopInfo;

/**
 * P4: the GST tax invoice as a one-page A4 PDF. No PDF library is installed (only GD, zlib, mbstring), so this writes the PDF itself:
 * Helvetica (WinAnsi) text and lines. shortcut: one page, about 18 lines; upgrade to a PDF library (e.g. TCPDF) for longer orders.
 */
final class InvoicePdf
{
    public const GSTIN = '36AAMCV3017H1Z9';

    private string $ops = '';

    /** @param array{no:string,issuedAt:string} $inv */
    public static function render(StoredOrder $o, array $inv): string
    {
        $pdf = new self();
        $intra = Invoice::intraState((string) $o->shipTo['state']);
        $y = 800;
        $pdf->text(40, $y, 'Tax Invoice', 18, true);
        $pdf->text(380, $y, 'Original for Recipient', 9);
        $y -= 26;
        $pdf->text(40, $y, ShopInfo::legalName(), 11, true);
        $y -= 13;
        foreach (self::wrap(ShopInfo::address(), 70) as $line) {
            $pdf->text(40, $y, $line, 9);
            $y -= 12;
        }
        $pdf->text(40, $y, 'GSTIN: ' . self::GSTIN . '   State: Telangana (36)', 9);
        $top = 774;
        $pdf->text(380, $top, 'Invoice No: ' . $inv['no'], 9, true);
        $pdf->text(380, $top - 13, 'Invoice Date: ' . gmdate('d M Y', (int) strtotime($inv['issuedAt'] . ' UTC') + 19800), 9);
        $pdf->text(380, $top - 26, 'Order No: ' . $o->orderNo, 9);
        $pdf->text(380, $top - 39, 'Place of supply: ' . $o->shipTo['state'], 9);
        $y = min($y - 24, $top - 62); // below both header columns
        $pdf->line(40, $y + 10, 555, $y + 10);
        $pdf->text(40, $y - 4, 'Bill to / Ship to', 9, true);
        $y -= 17;
        $pdf->text(40, $y, (string) $o->shipTo['name'], 9);
        $y -= 12;
        foreach (self::wrap($o->addressText(), 95) as $line) {
            $pdf->text(40, $y, $line, 9);
            $y -= 12;
        }
        $y -= 10;
        $cols = $intra ? [[40, 'Item'], [250, 'HSN'], [290, 'Qty'], [318, 'MRP'], [375, 'Taxable'], [440, 'CGST'], [490, 'SGST'], [530, 'Total']]
            : [[40, 'Item'], [250, 'HSN'], [290, 'Qty'], [318, 'MRP'], [385, 'Taxable'], [455, 'IGST'], [520, 'Total']];
        $pdf->line(40, $y + 12, 555, $y + 12);
        foreach ($cols as [$x, $h]) {
            $pdf->text($x, $y, $h, 8, true);
        }
        $pdf->line(40, $y - 5, 555, $y - 5);
        $y -= 18;
        $sum = ['taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'gross' => 0];
        foreach (self::lines($o) as $i) {
            $gross = $i['unitPricePaise'] * $i['quantity'] - (int) ($i['discountPaise'] ?? 0);
            $t = Invoice::fromTax($gross, (int) ($i['taxPaise'] ?? 0), $intra);
            foreach (['taxable', 'cgst', 'sgst', 'igst'] as $k) {
                $sum[$k] += $t[$k];
            }
            $sum['gross'] += $gross;
            $name = self::wrap((string) $i['name'], 40);
            $pdf->text(40, $y, $name[0], 8);
            $vals = $intra ? [[290, (string) $i['quantity']], [318, self::rs($i['unitPricePaise'])], [375, self::rs($t['taxable'])], [440, self::rs($t['cgst'])], [490, self::rs($t['sgst'])], [530, self::rs($gross)]]
                : [[290, (string) $i['quantity']], [318, self::rs($i['unitPricePaise'])], [385, self::rs($t['taxable'])], [455, self::rs($t['igst'])], [520, self::rs($gross)]];
            foreach ($vals as [$x, $v]) {
                $pdf->text($x, $y, $v, 8);
            }
            $y -= 12;
            for ($k = 1; $k < count($name); $k++) {
                $pdf->text(40, $y, $name[$k], 8);
                $y -= 11;
            }
            $y -= 3;
        }
        $pdf->line(40, $y + 8, 555, $y + 8);
        $y -= 8;
        $rows = [['Taxable value', $sum['taxable']]];
        if ($intra) {
            $rows[] = ['CGST', $sum['cgst']];
            $rows[] = ['SGST', $sum['sgst']];
        } else {
            $rows[] = ['IGST', $sum['igst']];
        }
        $rows[] = ['Invoice total (Rs.)', $sum['gross']];
        foreach ($rows as $n => [$label, $amt]) {
            $last = $n === count($rows) - 1;
            $pdf->text(380, $y, $label, 9, $last);
            $pdf->text(500, $y, self::rs($amt), 9, $last);
            $y -= 14;
        }
        $y -= 6;
        $pdf->text(40, $y, 'Amount in words: ' . Invoice::words($sum['gross']), 9);
        $y -= 40;
        $pdf->text(380, $y, 'For ' . ShopInfo::legalName(), 9, true);
        $y -= 34;
        $pdf->text(380, $y, 'Authorised signatory', 9);
        $pdf->text(40, 60, 'This is a computer-generated invoice.', 8);
        return $pdf->build();
    }

    /**
     * p12 B5: the items plus the delivery charge as its own line, GST inside it at the goods' highest rate.
     * shortcut: "same rate as goods" (highest slab when mixed) is the user's rule, flagged for the CA in CHANGES.md; change here if the CA says otherwise.
     * @return list<array<string,mixed>>
     */
    public static function lines(StoredOrder $o): array
    {
        if ($o->shippingPaise <= 0) {
            return $o->items;
        }
        $rate = 0;
        foreach ($o->items as $i) {
            $gross = $i['unitPricePaise'] * $i['quantity'] - (int) ($i['discountPaise'] ?? 0);
            $tax = (int) ($i['taxPaise'] ?? 0);
            $rate = $gross > $tax ? max($rate, (int) round($tax * 100 / ($gross - $tax))) : $rate;
        }
        return [...$o->items, ['name' => 'Shipping charge', 'quantity' => 1, 'unitPricePaise' => $o->shippingPaise, 'discountPaise' => 0,
            'taxPaise' => \Pratyangi\Support\Gst::inside($o->shippingPaise, $rate * 100)]];
    }

    private static function rs(int $paise): string
    {
        return number_format($paise / 100, 2, '.', ',');
    }

    /** @return list<string> */
    private static function wrap(string $s, int $width): array
    {
        return explode("\n", wordwrap(trim($s), $width, "\n", true)) ?: [''];
    }

    private function text(float $x, float $y, string $s, int $size, bool $bold = false): void
    {
        $win = (string) @iconv('UTF-8', 'Windows-1252//TRANSLIT', str_replace('₹', 'Rs.', $s));
        $esc = strtr($win, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
        $this->ops .= sprintf("BT /%s %d Tf %.1F %.1F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $esc);
    }

    private function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->ops .= sprintf("0.6 w %.1F %.1F m %.1F %.1F l S\n", $x1, $y1, $x2, $y2);
    }

    private function build(): string
    {
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Length ' . strlen($this->ops) . " >>\nstream\n" . $this->ops . "endstream",
        ];
        $out = "%PDF-1.4\n";
        $at = [];
        foreach ($objs as $n => $body) {
            $at[] = strlen($out);
            $out .= ($n + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($at as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
