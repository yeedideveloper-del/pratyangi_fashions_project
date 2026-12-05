<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/** DL4 / p12: the courier may already have this order (no answer after sending, or no ids in the answer), so it goes to "review", never retried. */
final class ShipmentMaybeBookedException extends \RuntimeException
{
}
