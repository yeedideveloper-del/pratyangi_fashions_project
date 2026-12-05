<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/**
 * p12: what the shop needs from the courier (Shiprocket), in the shop's own words. Real adapter: ShiprocketHttpClient; tests: tests/lib/FakeShiprocket.php.
 * Every method throws ShippingUnavailableException when the courier cannot be asked (not configured, down, timeout, unreadable answer); never anything else.
 */
interface ShippingClient
{
    /** Prepaid, $weightKg (v54c: weight per saree x sarees). @return array{serviceable:bool,prepaid:bool,city:?string,state:?string,days:?int,zone?:?string,couriers?:list<array>} */
    // COD-1: $cod = true asks for couriers that collect cash; "serviceable" then means COD is possible
    public function serviceability(string $pincode, float $weightKg = 0.5, bool $cod = false): array;

    /**
     * Creates one order at the courier: prepaid, or COD-1 cash on delivery when $s['cod'] is true (the courier collects the order total). $s: orderNo, orderDate (Y-m-d H:i), name, phone (10 digits), email, address, city, state, pincode,
     * items (list of name, sku, units, unitPaise), subTotalPaise (the amount paid), pickupName; v54c: weight (kg), length, breadth, height (cm).
     * Throws ShipmentMaybeBookedException when the order may already exist there (never create again automatically).
     * @param array<string,mixed> $s
     * @return array{orderId:string,shipmentId:string}
     */
    public function createShipment(array $s): array;

    /**
     * The current status of each waybill: created | packed | shipped | out | delivered | rto. Unknown waybills are left out.
     * @param list<string> $awbs
     * @return array<string,string>
     */
    public function track(array $awbs): array;
}
