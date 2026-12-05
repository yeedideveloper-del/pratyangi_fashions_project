<?php
declare(strict_types=1);

namespace Pratyangi\Demo;

use Pratyangi\Catalog\ProductImage;

/**
 * ALL the made-up data of the preview screens (DEMO_UI=true). Nothing here is read from or written to the database, the ERP, Razorpay or any mailbox.
 * Field names follow what the real code will return (money in integer paise, tax_rate as the ERP gives it), so replacing a method with a real
 * source changes the data source only, not the pages. docs/figma/DEMO_MAP.md lists every method and what replaces it.
 */
final class DemoData
{
    public const COUPON_CODE = 'WELCOME10';
    public const COUPON_PERCENT = 10;

    /** "₹12,499" (Indian grouping; paise only when there are some). */
    public static function inr(int $paise): string
    {
        $neg = $paise < 0;
        $paise = abs($paise);
        $whole = (string) intdiv($paise, 100);
        if (strlen($whole) > 3) {
            $whole = preg_replace('/\B(?=(\d{2})+$)/', ',', substr($whole, 0, -3)) . ',' . substr($whole, -3);
        }
        return ($neg ? '- ' : '') . '₹' . $whole . ($paise % 100 !== 0 ? '.' . str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT) : '');
    }

    /** Replaced by: the saved bag priced by the catalogue (sku, name, mrp, retail/offer price, tax_rate from the ERP). @return list<array<string,mixed>> */
    public static function lines(): array
    {
        $row = static fn (string $sku, string $name, string $variant, int $mrp, int $price): array => ['sku' => $sku, 'name' => $name, 'variant' => $variant, 'image' => ProductImage::resized(null, 320),
            'mrpPaise' => $mrp, 'pricePaise' => $price, 'qty' => 1, 'taxRate' => '5.00'];
        return [
            $row('DEMO-001', 'Kanchipuram Silk Saree', 'Maroon with Gold Zari', 1599900, 1249900),
            $row('DEMO-002', 'Banarasi Georgette Saree', 'Rose Pink with Silver Zari', 1199900, 899900),
            $row('DEMO-003', 'Chanderi Cotton Silk Saree', 'Emerald Green with Gold Border', 799900, 649900),
        ];
    }

    /**
     * The price rule of every order screen: Subtotal, Discount, GST (added on top, per line at the ERP tax_rate), Shipping, Total. Never "inclusive of all taxes".
     * Replaced by: the order pricing of the checkout API.
     * @param list<array<string,mixed>> $lines
     * @return array<string,int|string>
     */
    public static function summary(array $lines): array
    {
        $subtotal = $discount = $gst = $items = 0;
        $rates = [];
        foreach ($lines as $l) {
            $line = $l['pricePaise'] * $l['qty'];
            $off = intdiv($line * self::COUPON_PERCENT, 100);
            $subtotal += $line;
            $discount += $off;
            $gst += intdiv(($line - $off) * (int) round((float) $l['taxRate'] * 100) + 5000, 10000);
            $items += $l['qty'];
            $rates[(string) (float) $l['taxRate']] = true;
        }
        $shipping = 0;
        return ['items' => $items, 'subtotalPaise' => $subtotal, 'discountPaise' => $discount, 'gstPaise' => $gst, 'gstRate' => implode('/', array_keys($rates)), 'shippingPaise' => $shipping,
            'totalPaise' => $subtotal - $discount + $gst + $shipping, 'savingsPaise' => $discount];
    }

    /** Replaced by: GET /addresses (the customer's saved addresses). @return list<array<string,mixed>> */
    public static function addresses(): array
    {
        return [
            ['id' => 1, 'type' => 'Home', 'isDefault' => true, 'name' => 'Gaurav Kumar', 'phone' => '9876543210', 'line' => '50-1-16 Seethammadara Eenadu Main Road, near Sivalayam Visakhapatnam - 530013'],
            ['id' => 2, 'type' => 'Other', 'isDefault' => false, 'name' => 'Gaurav Kumar', 'phone' => '9876543210', 'line' => 'MG Road, Vijayawada Andhra Pradesh - 520010'],
            ['id' => 3, 'type' => 'Office', 'isDefault' => false, 'name' => 'Surya', 'phone' => '9876543210', 'line' => 'Level 1, Unit 2, Salarpuria Sattva Knowledge City, Sy. No. 83/1, Plot No. 2 Inorbit Mall Road, Raidurg Village, HITEC City, Hyderabad, Telangana 500081, India'],
        ];
    }

    /** Replaced by: the shipping rules of the shop. @return list<array<string,mixed>> */
    public static function deliveryOptions(): array
    {
        return [
            ['id' => 'standard', 'name' => 'Standard Delivery', 'price' => 'FREE', 'days' => '4 - 6 business days', 'note' => 'Reliable and safe delivery'],
            ['id' => 'express', 'name' => 'Express Delivery', 'price' => '₹99', 'days' => '2 - 3 business days', 'note' => 'Faster delivery'],
        ];
    }

    /** True once cash on delivery really exists (a later setting); until then the option shows "Coming soon" and cannot be chosen. */
    /** Replaced by: the payment methods Razorpay offers for the order. @return list<array<string,mixed>> */
    public static function paymentOptions(): array
    {
        return [
            ['id' => 'upi', 'title' => 'UPI (Recommended)', 'sub' => 'Pay using any UPI app', 'chips' => ['GPay', 'PhonePe', 'Paytm', 'BHIM'], 'enabled' => true],
            ['id' => 'card', 'title' => 'Credit / Debit Card', 'sub' => 'Visa, Mastercard, RuPay & more', 'chips' => ['Visa', 'Mastercard', 'RuPay'], 'enabled' => true],
        ];
    }

    /** Replaced by: the customer's membership record (a later feature). @return array<string,mixed> */
    public static function membership(): array
    {
        return [
            'current' => 'Silver',
            'tiers' => [
                ['id' => 'silver', 'name' => 'Silver', 'badge' => 'AVAILABLE TO ALL', 'text' => 'Try all our beautiful silver sarees today.', 'cta' => 'Continue with Silver'],
                ['id' => 'platinum', 'name' => 'Platinum', 'badge' => 'UNLOCKABLE', 'text' => 'Purchase a Silver saree to unlock Platinum Try-On.', 'cta' => 'Unlock with Silver Purchase'],
                ['id' => 'gold', 'name' => 'Gold', 'badge' => 'NOT AVAILABLE FOR TRY-ON', 'text' => 'Available for direct purchase only.', 'cta' => 'Get Gold Membership'],
            ],
            'benefits' => [
                ['Try-On Access', 'Silver Collection', 'Silver + Platinum Collection', 'Not Available'],
                ['Discount on Orders', '20% on first order', 'Extra offers & early access', '15% on bridal collections (above ₹15,000)'],
                ['Free Blouse Piece', '—', 'With every saree', 'With selected collections'],
                ['Early Access to New Arrivals', '—', '✓', '✓'],
                ['Exclusive Festival Offers', '✓', '✓', '✓'],
                ['Personal Styling Support', '—', '✓', '✓'],
            ],
            'why' => [['More Savings', 'Enjoy member-only discounts and offers'], ['Premium Collections', 'Get access to exclusive saree collections'], ['Early Access', 'Be the first to shop new arrivals'], ['Personalised Experience', 'Styling support and recommendations']],
            'faq' => [['How do I unlock Platinum Try-On access?', 'Purchase any Silver saree and Platinum Try-On unlocks on your account.'], ['Can I use multiple offers together?', 'One offer or coupon applies to an order, whichever saves you more.'], ['Is Try-On available for all collections?', 'Try-On is available for Silver and Platinum collections only.']],
        ];
    }

    /** Replaced by: the customer's reviews (a later feature). @return list<array<string,mixed>> */
    public static function reviews(): array
    {
        $lorem = 'Lorem ipsum dolor sit amet consectetur. Quis amet nunc orci auctor lectus in maecenas arcu augue. Egestas neque turpis etiam vel commodo nibh sem parturient tincidunt. Risus sed libero etiam maecenas sed lacus duis.';
        $row = static fn (int $id, string $text, int $photos): array => ['id' => $id, 'sku' => 'DEMO-001', 'name' => 'Kanchipuram Silk Saree', 'variant' => 'Maroon with Gold Zari', 'image' => ProductImage::resized(null, 320),
            'rating' => 4.5, 'text' => $text, 'photos' => $photos, 'date' => '5 Oct 2027'];
        return [$row(1, $lorem, 2), $row(2, 'Lorem ipsum dolor sit amet consectetur.', 5), $row(3, substr($lorem, 0, 135) . ' etiam.', 1), $row(4, 'Lovely drape and colour.', 0)];
    }

    /**
     * Replaced by: the customer's orders with the ERP's status (a later phase). UI7b: one mock order per status, in OrderCard's shape.
     * Dates are relative to $now so "delivered 2 days ago" stays inside the return window. @return list<array<string,mixed>>
     */
    public static function orders(?int $now = null): array
    {
        $now ??= time();
        $day = static fn (int $daysAgo): string => (new \DateTimeImmutable('@' . ($now - $daysAgo * 86400)))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('j M Y');
        $row = static function (string $no, string $name, int $paise, string $status, int $placedAgo, array $events, ?int $deliveredAgo = null) use ($now, $day): array {
            $ship = in_array($status, ['shipped', 'out', 'delivered', 'return'], true);
            return ['orderNo' => $no, 'placed' => $day($placedAgo), 'status' => $status, 'events' => array_map($day, $events),
                'items' => [['name' => $name, 'quantity' => 1, 'total' => self::inr($paise)]], 'itemsTotal' => self::inr($paise), 'tax' => '', 'taxRows' => [], 'total' => self::inr($paise),
                'paymentRef' => 'pay_DEMO' . substr($no, 2), 'paidOn' => $day($placedAgo), 'shipName' => 'Priya Sharma', 'shipCity' => 'Hyderabad, Telangana 500081',
                'address' => 'Priya Sharma, 12-3 Banjara Hills, Road No. 2, Hyderabad, Telangana 500081', 'courier' => $ship ? 'Delhivery' : '', 'awb' => $ship ? '1490' . substr($no, 2) . '2026' : '',
                'trackUrl' => $ship ? 'https://www.delhivery.com/track/package/1490' . substr($no, 2) . '2026' : '', 'deliveredAt' => $deliveredAgo === null ? null : $now - $deliveredAgo * 86400,
                'receipt' => '/i?demo-' . $no, 'demo' => true];
        };
        return [
            $row('PF12341', 'Chanderi Cotton Silk Saree', 680000, 'paid', 0, ['paid' => 0]),
            $row('PF12342', 'Kota Doria Saree', 520000, 'packed', 2, ['paid' => 2, 'packed' => 1]),
            $row('PF12343', 'Banarasi Georgette Saree', 1240000, 'shipped', 4, ['paid' => 4, 'packed' => 3, 'shipped' => 2]),
            $row('PF12344', 'Pochampally Ikat Saree', 910000, 'out', 6, ['paid' => 6, 'packed' => 5, 'shipped' => 4, 'out' => 0]),
            $row('PF12345', 'Kanchipuram Silk Saree', 1899900, 'delivered', 9, ['paid' => 9, 'packed' => 8, 'shipped' => 7, 'out' => 2, 'delivered' => 2], 2),
            $row('PF12346', 'Gadwal Silk Saree', 1450000, 'return', 20, ['paid' => 20, 'packed' => 19, 'shipped' => 18, 'out' => 16, 'delivered' => 16, 'return' => 14], 16),
            $row('PF12347', 'Maheshwari Silk Saree', 760000, 'cancelled', 12, ['paid' => 12, 'cancelled' => 11]),
            $row('PF12348', 'Mangalagiri Cotton Saree', 340000, 'refund', 5, ['paid' => 5, 'cancelled' => 4, 'refund' => 4]),
            $row('PF12349', 'Venkatagiri Silk Saree', 1120000, 'refunded', 25, ['paid' => 25, 'cancelled' => 24, 'refund' => 24, 'refunded' => 18]),
            $row('PF12350', 'Kanchipuram Pattu Saree', 1890000, 'refundedOos', 2, ['paid' => 2, 'refundedOos' => 2]), // GOLIVE2: sold to another buyer first, refunded automatically
        ];
    }

    /** Replaced by: delivered order lines with no review yet.
 @return list<array<string,mixed>> */
    public static function pendingReviews(): array
    {
        return [['id' => 5, 'sku' => 'DEMO-002', 'name' => 'Banarasi Georgette Saree', 'variant' => 'Rose Pink with Silver Zari', 'image' => ProductImage::resized(null, 320), 'date' => 'Delivered 2 Oct 2027']];
    }
}
