<?php
declare(strict_types=1);

use Pratyangi\Shipping\ShippingClient;
use Pratyangi\Shipping\ShippingUnavailableException;

/** p12: an in-memory Shiprocket for tests. Counts every call; $down makes every call fail like a dead server; $failCreates fails that many creates. */
final class FakeShiprocket implements ShippingClient
{
    /** @var array<string,array{serviceable:bool,prepaid:bool,city:?string,state:?string,days:?int}> */
    public array $pins = [];
    public bool $down = false;
    public string $downMessage = 'Shiprocket did not answer (fake)';
    public int $failCreates = 0;
    public bool $duplicate = false;
    /** @var array<string,int> */
    public array $calls = ['serviceability' => 0, 'createShipment' => 0, 'track' => 0];
    /** @var list<array<string,mixed>> */
    public array $booked = [];
    /** @var array<string,string> awb => status (a waybill appears once a courier is assigned in the panel) */
    public array $status = [];

    /** @var list<float> v54c: the weight asked for each serviceability call */
    public array $weights = [];

    /** @var list<bool> COD-1: the cod flag of each serviceability call */
    public array $codAsked = [];

    public function serviceability(string $pincode, float $weightKg = 0.5, bool $cod = false): array
    {
        $this->calls['serviceability']++;
        $this->weights[] = $weightKg;
        $this->codAsked[] = $cod;
        $this->guard();
        if ($cod) { // COD-1: a pin answers COD only with 'cod' => true
            $p = $this->pins[$pincode] ?? null;
            return $p !== null && ($p['cod'] ?? false) === true ? $p : ['serviceable' => false, 'prepaid' => false, 'city' => null, 'state' => null, 'days' => null];
        }
        return $this->pins[$pincode] ?? ['serviceable' => false, 'prepaid' => false, 'city' => null, 'state' => null, 'days' => null];
    }

    public function createShipment(array $s): array
    {
        $this->calls['createShipment']++;
        $this->guard();
        if ($this->failCreates > 0) {
            $this->failCreates--;
            throw new ShippingUnavailableException('order refused (fake)');
        }
        if ($this->duplicate) {
            throw new \Pratyangi\Shipping\ShipmentMaybeBookedException('Shiprocket: order id already exists (fake).');
        }
        $this->booked[] = $s;
        return ['orderId' => (string) (1000 + count($this->booked)), 'shipmentId' => (string) (2000 + count($this->booked))];
    }

    public function track(array $awbs): array
    {
        $this->calls['track']++;
        $this->guard();
        return array_intersect_key($this->status, array_flip($awbs));
    }

    private function guard(): void
    {
        if ($this->down) {
            throw new ShippingUnavailableException($this->downMessage);
        }
    }
}
