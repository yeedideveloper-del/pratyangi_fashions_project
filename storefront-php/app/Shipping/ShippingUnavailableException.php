<?php
declare(strict_types=1);

namespace Pratyangi\Shipping;

/** The courier (Shiprocket) could not be asked or did not give a usable answer. The message is short and never holds customer data or the login. */
final class ShippingUnavailableException extends \RuntimeException
{
}
