<?php
declare(strict_types=1);

// No database, no network. SMS3: every template equals the DLT approval report byte for byte (variables as {#num#}/{#alp#}) and renders
// to its exact text; an empty DLT ID is never sent; {#num#} is digits only, {#alp#} at most 30 characters.
require __DIR__ . '/lib/TestCase.php';
require dirname(__DIR__) . '/app/bootstrap.php';

use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\SmsException;
use Pratyangi\Sms\SmsTemplates;

$t = new TestCase('sms_templates_test');

// The STPL DLT approval report, copied as given (JSON "\n" = newline): key => [template ID, text]
$sig = '-PRATYANGI FASHIONS';
$dlt = [
    'PF_OTP_V2' => ['1777179345137416115', "{#num#} is the OTP for your PRATYANGI FASHIONS account. Valid for 10 minutes. Do not share it with anyone.\n" . $sig],
    'PF_CUSTOMER_ACCOUNT_CREATED_v2' => ['1777179361935407889', "Welcome {#alp#}! Your account with PRATYANGI FASHIONS has been created successfully.\n" . $sig],
    'PF_PWD_CHANGED' => ['1777179344938155887', 'Your PRATYANGI FASHIONS password was changed on {#alp#}. If this was not you, contact us at {#num#}. ' . $sig],
    'PF_ORDER_PLACED' => ['1777179344961746444', 'Thank you! Your PRATYANGI FASHIONS order {#alp#} for Rs.{#num#} is confirmed. Track: https://pratyangi.com/orders?{#alp#} ' . $sig],
    'PF_PAY_FAILED' => ['1777179344972779537', 'Payment for your PRATYANGI FASHIONS order {#alp#} of Rs.{#num#} failed. Any amount debited will be refunded in 5-7 days. ' . $sig],
    'PF_SHIPPED' => ['1777179345023328684', 'Your PRATYANGI FASHIONS order {#alp#} is shipped via {#alp#}, AWB {#alp#}. Track: https://pratyangi.com/orders?{#alp#}' . str_repeat(' ', 46) . $sig],
    'PF_OUT_DELIVERY' => ['1777179345035352432', "Your PRATYANGI FASHIONS order {#alp#} is out for delivery today. Please keep Rs.{#num#} ready if it is Cash on Delivery.\n" . $sig],
    'PF_DELIVERED' => ['1777179345040118919', "Your PRATYANGI FASHIONS order {#alp#} has been delivered. Thank you for shopping with us!\n" . $sig],
    'PF_CANCEL_REFUND' => ['1777179345046325227', "Your PRATYANGI FASHIONS order {#alp#} has been cancelled. Refund of Rs.{#num#} will reach your account in 5-7 days.\n" . $sig],
    'PF_CANCEL_NOPAY' => ['1777179345050421110', "Your PRATYANGI FASHIONS order {#alp#} has been cancelled. No payment was taken.\n" . $sig],
    'PF_REFUND' => ['1777179345055595954', "Refund of Rs.{#num#} for your PRATYANGI FASHIONS order {#alp#} has been processed. It will reach your account in 5-7 working days.\n" . $sig],
    'PF_RETURN_RECEIVED' => ['1777179345065175307', "We have received return request {#alp#} for your PRATYANGI FASHIONS order {#alp#}. We will update you within 48 hours.\n" . $sig],
    'PF_RETURN_PICKUP' => ['1777179345073885095', "Return request {#alp#} for your PRATYANGI FASHIONS order {#alp#} is approved. Pickup is scheduled on {#alp#}.\n" . $sig],
    'PF_RETURN_REJECTED' => ['1777179345081112539', "Return request {#alp#} for your PRATYANGI FASHIONS order {#alp#} could not be approved. Please call {#num#} for help.\n" . $sig],
    'PF_COD_CONFIRM' => ['1777179345087876396', "Please confirm your PRATYANGI FASHIONS COD order {#alp#} for Rs.{#num#}. Reply or call {#num#} to confirm.\n" . $sig],
    'PF_INVOICE' => ['1777179345100692758', "Payment of Rs.{#num#} received for your PRATYANGI FASHIONS order {#alp#}. View your invoice: https://pratyangi.com/i?{#alp#}\n" . $sig],
    'PF_BACK_IN_STOCK2' => ['1777179568692137518', "Hi, {#alp#} you asked us to notify you about is back in stock at Pratyangi Fashions. View: {#alp#}\n- Pratyangi Fashions"],
];

// sample values per variable name; rendering = the DLT text with each variable filled in turn
$o = 'PF1023';
$sample = ['v' => '482913', 'name' => 'Asha', 'datetime' => '31-10-2026 05:45 PM', 'phone' => '9989233328', 'order' => $o, 'amount' => '1900',
    'courier' => 'Delhivery', 'awb' => '1234567890', 'ret' => 'R551', 'date' => '04-11-2026', 'code' => 'aB3xK9', 'product' => 'Banarasi Silk Saree', 'url' => 'https://pratyangi.com/p/A1B2C3'];
$varsOf = static function (string $key) use ($sample): array {
    preg_match_all('/\{([a-z]+)\}/', SmsTemplates::TEXTS[$key], $m);
    return array_intersect_key($sample, array_flip($m[1]));
};
// GSM-7: one SMS holds 160 characters, a long one 153 per part (every character here is in the basic GSM set)
$segments = static fn (string $text): int => strlen($text) <= 160 ? 1 : (int) ceil(strlen($text) / 153);

$t->test('the set is exactly the 17 DLT templates with their IDs; no other template remains', function () use ($t, $dlt): void {
    $t->same(array_keys($dlt), array_keys(SmsTemplates::TEXTS));
    $t->same(array_map(static fn (array $d): string => $d[0], $dlt), SmsTemplates::IDS);
});
foreach ($dlt as $key => [$id, $text]) {
    $t->test($key . ': byte for byte the DLT text; renders with values in place', function () use ($t, $key, $text, $varsOf, $segments): void {
        $t->same(bin2hex($text), bin2hex(SmsTemplates::dltText($key)), 'DLT text (hex)');
        $vars = $varsOf($key);
        $rendered = SmsTemplates::render($key, $vars);
        $expected = $text;
        preg_match_all('/\{([a-z]+)\}/', SmsTemplates::TEXTS[$key], $names);
        foreach ($names[1] as $n) {
            $expected = (string) preg_replace('/\{#(num|alp)#\}/', $vars[$n], $expected, 1);
        }
        $t->same($expected, $rendered);
        $worst = (string) preg_replace_callback('/\{([a-z]+)\}/', static fn (array $m): string => str_repeat('9', in_array($m[1], SmsTemplates::NUM, true) ? ($m[1] === 'phone' ? 10 : 7) : 30), SmsTemplates::TEXTS[$key]);
        echo sprintf("  segments %-31s sample %d (%3d chars), longest values %d (%3d chars)\n", $key, $segments($rendered), strlen($rendered), $segments($worst), strlen($worst));
    });
}

$t->test('variable formats: {#num#} digits only (amount, phone, OTP), datetime (IST), date', function () use ($t): void {
    $t->same('1900', SmsTemplates::amount(189999));
    $t->same('0', SmsTemplates::amount(0));
    $t->same('100000', SmsTemplates::amount(10000000)); // no commas
    $ts = (new DateTimeImmutable('2026-10-31 12:15:00', new DateTimeZone('UTC')))->getTimestamp(); // 17:45 in India
    $t->same('31-10-2026 05:45 PM', SmsTemplates::datetime($ts));
    $t->same('31-10-2026', SmsTemplates::date($ts));
    $t->same('9989233328', SmsTemplates::phone('+91 99892 33328'));
    foreach ([['amount', '1,900'], ['amount', '₹1900'], ['amount', '19.50'], ['datetime', '2026-10-31 17:45'], ['date', '31/10/2026'], ['phone', '+919989233328'], ['phone', '99892'], ['v', '48A913']] as [$var, $bad]) {
        $vars = ['order' => 'PF1', 'amount' => '1', 'datetime' => '31-10-2026 05:45 PM', 'date' => '04-11-2026', 'phone' => '9989233328', 'ret' => 'R1', 'code' => 'x', 'v' => '123456'];
        $vars[$var] = $bad;
        $key = ['amount' => 'PF_ORDER_PLACED', 'datetime' => 'PF_PWD_CHANGED', 'date' => 'PF_RETURN_PICKUP', 'phone' => 'PF_COD_CONFIRM', 'v' => 'PF_OTP_V2'][$var];
        $t->throws(SmsException::class, fn () => SmsTemplates::render($key, $vars), $var . ' ' . $bad);
    }
});

$t->test('a {#alp#} value over 30 characters, an empty value or a missing value is refused', function () use ($t): void {
    $t->same('Welcome ' . str_repeat('a', 30) . '!', strtok(SmsTemplates::render('PF_CUSTOMER_ACCOUNT_CREATED_v2', ['name' => str_repeat('a', 30)]), ' ') . ' ' . str_repeat('a', 30) . '!');
    $e = $t->throws(SmsException::class, fn () => SmsTemplates::render('PF_CUSTOMER_ACCOUNT_CREATED_v2', ['name' => str_repeat('a', 31)]));
    $t->ok(!str_contains($e->getMessage(), 'aaaa'), 'the refusal never repeats the value');
    $t->throws(SmsException::class, fn () => SmsTemplates::render('PF_CUSTOMER_ACCOUNT_CREATED_v2', ['name' => '']));
    $t->throws(SmsException::class, fn () => SmsTemplates::render('PF_CUSTOMER_ACCOUNT_CREATED_v2', []));
    $t->throws(SmsException::class, fn () => SmsTemplates::render('PF_NOPE', []));
    $t->throws(SmsException::class, fn () => SmsTemplates::render('PF_WELCOME', ['name' => 'Asha']), 'the old welcome template is gone');
});

$t->test('empty DLT template ID = refused, the provider is never called', function () use ($t): void {
    // an address nothing listens on: if the gateway tried to send, the error would be "could not be reached", not "no DLT template ID"
    $gw = new HttpSmsGateway('http://127.0.0.1:1/api', 'u', 'k', 'PRATYA', 1, null, null, 'x {#var#}', array_fill_keys(array_keys(SmsTemplates::IDS), ''));
    $e = $t->throws(SmsException::class, fn () => $gw->sendOtp('+919876543210', '482913'));
    $t->contains('no DLT template ID', $e->getMessage());
    $t->ok(!str_contains($e->getMessage(), '9876543210') && !str_contains($e->getMessage(), '482913'), 'no number or code in the message');
    $e = $t->throws(SmsException::class, fn () => $gw->send('+919876543210', 'PF_DELIVERED', ['order' => 'PF1023']));
    $t->contains('PF_DELIVERED has no DLT template ID', $e->getMessage());
    // a value over 30 characters is refused before anything else, even with an ID set
    $withId = new HttpSmsGateway('http://127.0.0.1:1/api', 'u', 'k', 'PRATYA', 1);
    $e = $t->throws(SmsException::class, fn () => $withId->send('+919876543210', 'PF_CUSTOMER_ACCOUNT_CREATED_v2', ['name' => str_repeat('b', 31)]));
    $t->contains('longer than 30', $e->getMessage());
});
exit($t->finish());
