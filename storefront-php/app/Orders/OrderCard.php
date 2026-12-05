<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Demo\DemoData;

/**
 * UI7b: one order as the pages show it (My Orders, order detail, receipt), for a real StoredOrder and for the DEMO_UI mock orders alike.
 * Every amount comes from the server (the order as stored at payment time), never from the browser.
 * Status keys: paid, packed, shipped, out, delivered (the timeline) and cancelled, refund, refunded, return (off the timeline).
 * A real order's steps after Paid come from its courier shipment (shipment_status, sql/009), not from the ERP.
 * shortcut: per-step dates are not kept, so only Paid and the latest step show a date; keep a status history if shoppers ask for every date.
 */
final class OrderCard
{
    /** COD-1: COD_REFUND_TEXT_ON (App sets it): the UPI refund text for returned COD orders */
    public static bool $codRefundText = false;

    public const STEPS = ['paid' => 'Paid', 'packed' => 'Packed', 'shipped' => 'Shipped', 'out' => 'Out for delivery', 'delivered' => 'Delivered'];
    public const OFF = ['cancelled' => 'Cancelled', 'refund' => 'Refund in progress', 'refunded' => 'Refunded', 'refundedOos' => 'Refunded - out of stock', 'return' => 'Return requested', 'rto' => 'Returned to sender'];

    /** @return array<string,mixed> */
    /**
     * P3: catalogue picture of each order line. "SKU@colourId" -> that colour's own first photo (never the product cover, which switches to
     * another colour once the ordered one sells out); a plain SKU -> the product picture. Paths are the ERP's own (what /img accepts).
     * @param list<array<string,mixed>> $products catalogue rows (CatalogMapper::toDto) @return array<string,string>
     */
    public static function photoMap(array $products): array
    {
        $map = [];
        foreach ($products as $p) {
            $sku = (string) ($p['sku'] ?? '');
            if (is_string($p['imagePath'] ?? null) && $p['imagePath'] !== '') {
                $map[$sku] = $p['imagePath'];
            }
            foreach ($p['colours'] ?? [] as $c) {
                if (($c['photos'][0]['url'] ?? '') !== '') {
                    $map[$sku . '@' . $c['id']] = $c['photos'][0]['url'];
                }
            }
        }
        return $map;
    }

    /** The <img> src for one order line: its own photo, else the neutral "no photo" picture (never another product's). @param array<string,string> $map */
    public static function photoSrc(array $map, string $sku, int $w = 160, ?string $stored = null): string
    {
        $path = $stored !== null && $stored !== '' ? $stored : ($map[$sku] ?? null); // P4: the photo saved at order time first
        return $path === null ? '/assets/images/no-photo.svg' : '/img?src=' . rawurlencode(ltrim($path, '/')) . '&w=' . $w;
    }

    public static function fromStored(StoredOrder $o, ?string $receiptKey): array
    {
        $paidAt = $o->paidAt ?? $o->createdAt;
        $ship = in_array($o->shipmentStatus, ['packed', 'shipped', 'out', 'delivered', 'rto', 'cancelled'], true) ? $o->shipmentStatus : null; // p15: cancelled = ERP Cancelled (off the timeline)
        $latest = $o->lastTrackedAt !== null ? self::day($o->lastTrackedAt) : '';
        $events = ['paid' => self::day($paidAt)];
        $steps = array_keys(self::STEPS);
        foreach ($steps as $i => $step) {
            if ($ship !== null && $ship !== 'rto' && $i > 0 && $i <= (int) array_search($ship, $steps, true)) {
                $events[$step] = isset($o->shipmentEvents[$step]) ? self::day((float) $o->shipmentEvents[$step]) : ($step === $ship ? $latest : ''); // p16: each step its own date
            }
        }
        if ($ship === 'rto') {
            $events['rto'] = $latest;
        }
        return [
            'orderNo' => $o->orderNo,
            'placed' => self::day($o->createdAt),
            'status' => $o->status === StoredOrder::NOT_FULFILLED ? 'refund' : ($o->status === StoredOrder::REFUNDED_OOS ? 'refundedOos' : ($ship ?? 'paid')),
            'events' => $events,
            'items' => array_map(static fn (array $i): array => ['sku' => (string) ($i['sku'] ?? ''), 'name' => $i['name'], 'quantity' => $i['quantity'], 'total' => DemoData::inr($i['unitPricePaise'] * $i['quantity']), 'image' => $i['imagePath'] ?? null], $o->items),
            'itemsTotal' => DemoData::inr($o->itemsTotalPaise),
            'tax' => $o->taxPaise > 0 ? DemoData::inr($o->taxPaise) : '',
            'taxRows' => self::taxRows($o),
            'total' => DemoData::inr($o->paidAmountPaise ?? $o->totalPaise),
            'paymentRef' => (string) $o->paymentRef,
            'paidOn' => self::day($paidAt),
            'shipName' => $o->shipTo['name'],
            'shipPhone' => \Pratyangi\Address\Address::formatPhone((string) $o->shipTo['phone']), // SF3: shown with the delivery address
            'shipCity' => $o->shipTo['city'] . ', ' . $o->shipTo['state'] . ' ' . $o->shipTo['pincode'],
            'address' => $o->addressText(),
            'courier' => (string) $o->courier, 'awb' => (string) $o->awb, 'trackUrl' => (string) $o->awb !== '' ? 'https://shiprocket.co/tracking/' . rawurlencode((string) $o->awb) : '', // p15: same link the ERP gives
            // shortcut: the return window counts from the poll that saw "delivered", not the courier's own delivery time
            'deliveredAt' => $ship === 'delivered' && $o->lastTrackedAt !== null ? (int) $o->lastTrackedAt : null,
            'cod' => $o->paymentMethod === 'COD' ? ($o->paidAt === null ? 'due' : 'paid') : '', // COD-1: due = cash not collected yet
            'codFee' => $o->codFeePaise > 0 ? DemoData::inr($o->codFeePaise) : '',
            'receipt' => $receiptKey !== null && $o->paidAt !== null && $o->paymentMethod !== 'COD' ?'/i?' . ReceiptCode::make($o->id, $receiptKey) : '',
            'demo' => false,
        ];
    }

    /** Before it is shipped an order can be cancelled. */
    /**
     * FIX3: the GST inside the paid price: CGST + SGST for a Telangana delivery, else IGST, each the sum of the per-line figures.
     * An order from before per-line GST was saved shows its total GST only. @return list<array{0:string,1:string}>
     */
    public static function taxRows(StoredOrder $o): array
    {
        $lines = array_map(static fn (array $i): int => (int) ($i['taxPaise'] ?? 0), $o->items);
        if (array_sum($lines) === 0) {
            return $o->taxPaise > 0 ? [['GST (included)', DemoData::inr($o->taxPaise)]] : [];
        }
        $s = \Pratyangi\Support\Gst::split($lines, $o->shipTo['state']);
        return $s['igst'] > 0 ? [['IGST (included)', DemoData::inr($s['igst'])]] : [['CGST (included)', DemoData::inr($s['cgst'])], ['SGST (included)', DemoData::inr($s['sgst'])]];
    }

    public static function canCancel(array $card): bool
    {
        return in_array($card['status'], ['paid', 'packed'], true);
    }

    /** After delivery, within RETURN_WINDOW_DAYS of the delivery day. */
    public static function canReturn(array $card, int $windowDays, int $now): bool
    {
        return $card['status'] === 'delivered' && $card['deliveredAt'] !== null && $windowDays > 0 && $now <= (int) $card['deliveredAt'] + $windowDays * 86400;
    }

    public static function label(string $status): string
    {
        return self::STEPS[$status] ?? self::OFF[$status] ?? 'Paid';
    }

    private static function day(float $unix): string
    {
        return (new \DateTimeImmutable('@' . (int) $unix))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('j M Y');
    }
}
