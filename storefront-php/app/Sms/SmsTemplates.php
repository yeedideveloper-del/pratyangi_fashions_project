<?php
declare(strict_types=1);

namespace Pratyangi\Sms;

/**
 * The DLT-approved SMS templates (SMS3): the FULL final text of each, signature included, exactly as approved ("\n" is a real newline;
 * PF_SHIPPED really has 46 spaces before its signature). Each {name} is one DLT variable: {#num#} for the NUM names, {#alp#} for the others
 * (tests/sms_templates_test.php proves every text equals the DLT report byte for byte). An empty ID = the gateway refuses it, the provider is never called.
 * Variables: {#num#} digits only ({amount} whole rupees, {phone} 10 digits, {v} the OTP); {#alp#} at most 30 characters, no line break;
 * {datetime} "dd-mm-YYYY hh:mm AM/PM" IST, {date} "dd-mm-YYYY". render() refuses anything else.
 */
final class SmsTemplates
{
    public const TEXTS = [
        'PF_OTP_V2' => "{v} is the OTP for your PRATYANGI FASHIONS account. Valid for 10 minutes. Do not share it with anyone.\n-PRATYANGI FASHIONS",
        'PF_CUSTOMER_ACCOUNT_CREATED_v2' => "Welcome {name}! Your account with PRATYANGI FASHIONS has been created successfully.\n-PRATYANGI FASHIONS",
        'PF_PWD_CHANGED' => 'Your PRATYANGI FASHIONS password was changed on {datetime}. If this was not you, contact us at {phone}. -PRATYANGI FASHIONS',
        'PF_ORDER_PLACED' => 'Thank you! Your PRATYANGI FASHIONS order {order} for Rs.{amount} is confirmed. Track: https://pratyangi.com/orders?{order} -PRATYANGI FASHIONS',
        'PF_PAY_FAILED' => 'Payment for your PRATYANGI FASHIONS order {order} of Rs.{amount} failed. Any amount debited will be refunded in 5-7 days. -PRATYANGI FASHIONS',
        'PF_SHIPPED' => 'Your PRATYANGI FASHIONS order {order} is shipped via {courier}, AWB {awb}. Track: https://pratyangi.com/orders?{order}                                              -PRATYANGI FASHIONS',
        'PF_OUT_DELIVERY' => "Your PRATYANGI FASHIONS order {order} is out for delivery today. Please keep Rs.{amount} ready if it is Cash on Delivery.\n-PRATYANGI FASHIONS",
        'PF_DELIVERED' => "Your PRATYANGI FASHIONS order {order} has been delivered. Thank you for shopping with us!\n-PRATYANGI FASHIONS",
        'PF_CANCEL_REFUND' => "Your PRATYANGI FASHIONS order {order} has been cancelled. Refund of Rs.{amount} will reach your account in 5-7 days.\n-PRATYANGI FASHIONS",
        'PF_CANCEL_NOPAY' => "Your PRATYANGI FASHIONS order {order} has been cancelled. No payment was taken.\n-PRATYANGI FASHIONS",
        'PF_REFUND' => "Refund of Rs.{amount} for your PRATYANGI FASHIONS order {order} has been processed. It will reach your account in 5-7 working days.\n-PRATYANGI FASHIONS",
        'PF_RETURN_RECEIVED' => "We have received return request {ret} for your PRATYANGI FASHIONS order {order}. We will update you within 48 hours.\n-PRATYANGI FASHIONS",
        'PF_RETURN_PICKUP' => "Return request {ret} for your PRATYANGI FASHIONS order {order} is approved. Pickup is scheduled on {date}.\n-PRATYANGI FASHIONS",
        'PF_RETURN_REJECTED' => "Return request {ret} for your PRATYANGI FASHIONS order {order} could not be approved. Please call {phone} for help.\n-PRATYANGI FASHIONS",
        'PF_COD_CONFIRM' => "Please confirm your PRATYANGI FASHIONS COD order {order} for Rs.{amount}. Reply or call {phone} to confirm.\n-PRATYANGI FASHIONS",
        'PF_INVOICE' => "Payment of Rs.{amount} received for your PRATYANGI FASHIONS order {order}. View your invoice: https://pratyangi.com/i?{code}\n-PRATYANGI FASHIONS",
        'PF_BACK_IN_STOCK2' => "Hi, {product} you asked us to notify you about is back in stock at Pratyangi Fashions. View: {url}\n- Pratyangi Fashions", // SMS-BIS-1
    ];

    /** DLT template IDs from the STPL approval report. Empty = never sent. */
    public const IDS = [
        'PF_OTP_V2' => '1777179345137416115', 'PF_CUSTOMER_ACCOUNT_CREATED_v2' => '1777179361935407889', 'PF_PWD_CHANGED' => '1777179344938155887',
        'PF_ORDER_PLACED' => '1777179344961746444', 'PF_PAY_FAILED' => '1777179344972779537', 'PF_SHIPPED' => '1777179345023328684',
        'PF_OUT_DELIVERY' => '1777179345035352432', 'PF_DELIVERED' => '1777179345040118919', 'PF_CANCEL_REFUND' => '1777179345046325227',
        'PF_CANCEL_NOPAY' => '1777179345050421110', 'PF_REFUND' => '1777179345055595954', 'PF_RETURN_RECEIVED' => '1777179345065175307',
        'PF_RETURN_PICKUP' => '1777179345073885095', 'PF_RETURN_REJECTED' => '1777179345081112539', 'PF_COD_CONFIRM' => '1777179345087876396',
        'PF_INVOICE' => '1777179345100692758', 'PF_BACK_IN_STOCK2' => '1777179568692137518',
    ];

    /** The {#num#} variables (digits only); every other name is {#alp#}. */
    public const NUM = ['v', 'amount', 'phone'];

    public const MAX_VAR = 30;

    /** Extra value rules per variable name, on top of NUM = digits and the 30-character limit (and no newline). */
    private const FORMATS = [
        'amount' => '/^\d+$/',
        'datetime' => '/^\d{2}-\d{2}-\d{4} \d{2}:\d{2} (AM|PM)$/',
        'date' => '/^\d{2}-\d{2}-\d{4}$/',
        'phone' => '/^\d{10}$/',
    ];

    /**
     * The template's final text with the values in place.
     * @param array<string,string|int> $vars name => value (formatted with the helpers below)
     * @throws SmsException for an unknown template, a missing value, a value over 30 characters or in the wrong format (the message names the variable only)
     */
    public static function render(string $key, array $vars): string
    {
        if (!isset(self::TEXTS[$key])) {
            throw new SmsException('Unknown SMS template ' . $key . '.');
        }
        return (string) preg_replace_callback('/\{([a-z]+)\}/', static function (array $m) use ($key, $vars): string {
            if (!array_key_exists($m[1], $vars)) {
                throw new SmsException('SMS template ' . $key . ': no value for {' . $m[1] . '}.');
            }
            $value = (string) $vars[$m[1]];
            if (mb_strlen($value) > self::MAX_VAR || $value === '' || preg_match('/[\r\n]/', $value) === 1) {
                throw new SmsException('SMS template ' . $key . ': {' . $m[1] . '} is empty, longer than ' . self::MAX_VAR . ' characters or has a line break.');
            }
            $digits = !in_array($m[1], self::NUM, true) || preg_match('/^\d+$/', $value) === 1;
            if (!$digits || (isset(self::FORMATS[$m[1]]) && preg_match(self::FORMATS[$m[1]], $value) !== 1)) {
                throw new SmsException('SMS template ' . $key . ': {' . $m[1] . '} is not in the agreed format.');
            }
            return $value;
        }, self::TEXTS[$key]);
    }

    /** The text as the DLT report shows it: each {name} as {#num#} or {#alp#}. */
    public static function dltText(string $key): string
    {
        return (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $m): string => in_array($m[1], self::NUM, true) ? '{#num#}' : '{#alp#}', self::TEXTS[$key]);
    }

    /** SF3: {order} + {amount} of PF_ORDER_PLACED / PF_PAY_FAILED: the order number and the amount in whole rupees (the approved Rs.{#num#}). */
    public static function orderVars(string $orderNo, int $paise): array
    {
        return ['order' => $orderNo, 'amount' => self::amount($paise)];
    }

    /** 189999 paise -> "1900": whole rupees (rounded), no commas, no ₹. */
    public static function amount(int $paise): string
    {
        return (string) (int) round($paise / 100);
    }

    /** "31-10-2026 05:45 PM" in India time. */
    public static function datetime(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d-m-Y h:i A');
    }

    /** "31-10-2026" in India time. */
    public static function date(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d-m-Y');
    }

    /** "+91 99892 33328" -> "9989233328" (the last 10 digits). */
    public static function phone(string $number): string
    {
        return substr((string) preg_replace('/\D/', '', $number), -10);
    }
}
