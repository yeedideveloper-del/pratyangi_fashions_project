<?php
declare(strict_types=1);

// p24: the pincode answer feeds the delivery card: "eta" = weekday + date in IST. No database, fake courier. Run: php tests/pincode_card_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/FakeShiprocket.php';

use Pratyangi\Shipping\PincodeCheck;

$t = new TestCase('pincode_card_test');
$fake = new FakeShiprocket();
$fake->pins['500072'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Hyderabad', 'state' => 'Telangana', 'days' => 3];
$fake->pins['110001'] = ['serviceable' => true, 'prepaid' => true, 'city' => null, 'state' => null, 'days' => null];
$clock = new FixedClock(1795000000.0); // 2026-11-17 10:26 UTC = 15:56 IST
$check = new PincodeCheck($fake, Tmp::dir('pf_pincard_'), $clock);

$t->test('a serviceable pin with days: eta = weekday, day month (IST), message keeps the old text', function () use ($t, $check, $clock): void {
    $r = $check->check('500072');
    $want = gmdate('D, j M', (int) $clock->now() + 19800 + 3 * 86400);
    $t->same(['ok', 3, $want], [$r['status'], $r['days'], $r['eta']]);
    $t->same('Delivers to 500072 by ' . gmdate('j M', (int) $clock->now() + 19800 + 3 * 86400), $r['message']);
    $t->ok(preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{1,2} [A-Z][a-z]{2}$/', (string) $r['eta']) === 1, 'format Thu, 19 Nov');
});
$t->test('v54: no estimate = the zone\'s usual days (110001 = metro zone C, 4 days, Sundays skipped)', function () use ($t, $check, $clock): void {
    $r = $check->check('110001');
    $t->same(['ok', 'C', 4, \Pratyangi\Shipping\Zones::deliveryDate((int) $clock->now(), 4)], [$r['status'], $r['zone'], $r['days'], $r['eta']]);
});
$t->test('not serviceable and invalid pins carry no eta', function () use ($t, $check): void {
    $t->same([null, 'no'], [$check->check('999999')['eta'], $check->check('999999')['status']]);
    $t->same([null, 'invalid'], [$check->check('12')['eta'], $check->check('12')['status']]);
});
exit($t->finish());
