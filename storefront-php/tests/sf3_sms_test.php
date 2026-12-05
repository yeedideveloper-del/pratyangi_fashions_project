<?php
declare(strict_types=1);

// SF3: building every approved SMS text with real-shaped values; the order SMS variables. No database. Run: tools\run_db.ps1 -Only sf3_sms_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Sms\SmsTemplates as T;

$t = new TestCase('sf3_sms_test');
$sample = ['v' => '482913', 'name' => 'Lakshmi', 'datetime' => '09-11-2026 05:45 PM', 'phone' => '9989233328', 'order' => 'PF-BDQJMEVTRVXT', 'amount' => '3598',
    'courier' => 'Delhivery', 'awb' => '1234567890123', 'ret' => 'RET-1024', 'date' => '12-11-2026', 'code' => 'Ab12Cd34Ef', 'product' => 'Banarasi Silk Saree', 'url' => 'https://pratyangi.com/p/A1B2C3'];

$t->test('every approved template builds: values in place, nothing left over, the rest byte for byte the DLT text', function () use ($t, $sample): void {
    foreach (array_keys(T::TEXTS) as $key) {
        preg_match_all('/\{([a-z]+)\}/', T::TEXTS[$key], $m);
        $text = T::render($key, array_intersect_key($sample, array_flip($m[1])));
        $t->ok(!str_contains($text, '{'), $key . ': no variable left');
        $pattern = '/^' . str_replace(['\{\#num\#\}', '\{\#alp\#\}'], ['\d+', '[^\r\n]{1,30}'], preg_quote(T::dltText($key), '/')) . '$/Du';
        $t->ok(preg_match($pattern, $text) === 1, $key . ': matches its DLT text');
        $t->ok(T::IDS[$key] !== '', $key . ': has a DLT template ID');
    }
});

$t->test('order SMS: order number + whole rupees (Rs.{#num#}), exact approved wording', function () use ($t): void {
    $t->same(['order' => 'PF-BDQJMEVTRVXT', 'amount' => '3598'], T::orderVars('PF-BDQJMEVTRVXT', 359800));
    $t->same('3599', T::orderVars('X', 359850)['amount'], 'paise are rounded to the rupee (the template takes digits only)');
    $t->same('Thank you! Your PRATYANGI FASHIONS order PF-BDQJMEVTRVXT for Rs.3598 is confirmed. Track: https://pratyangi.com/orders?PF-BDQJMEVTRVXT -PRATYANGI FASHIONS',
        T::render('PF_ORDER_PLACED', T::orderVars('PF-BDQJMEVTRVXT', 359800)));
    $t->same('Payment for your PRATYANGI FASHIONS order PF-BDQJMEVTRVXT of Rs.3598 failed. Any amount debited will be refunded in 5-7 days. -PRATYANGI FASHIONS',
        T::render('PF_PAY_FAILED', T::orderVars('PF-BDQJMEVTRVXT', 359800)));
    $t->same("Welcome Lakshmi! Your account with PRATYANGI FASHIONS has been created successfully.\n-PRATYANGI FASHIONS", T::render('PF_CUSTOMER_ACCOUNT_CREATED_v2', ['name' => 'Lakshmi']));
});

$t->test('bad values are refused, never sent half-built', function () use ($t): void {
    foreach ([['PF_ORDER_PLACED', ['order' => 'X', 'amount' => '35.98']], ['PF_ORDER_PLACED', ['order' => str_repeat('A', 31), 'amount' => '1']], ['PF_PAY_FAILED', ['order' => 'X']]] as [$k, $v]) {
        try {
            T::render($k, $v);
            $t->ok(false, $k . ' should be refused');
        } catch (\Pratyangi\Sms\SmsException) {
            $t->ok(true);
        }
    }
});

exit($t->finish());
