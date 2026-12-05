<?php
declare(strict_types=1);

// SEO37: the honeypot on the email sign-in, sign-up and forgot-password forms. No database: a filled field is refused before the handler runs,
// so the app's database factory (which throws in Helpers::app) is never reached; an empty field reaches the real handler (proved by a non-honeypot answer).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

$t = new TestCase('honeypot_test');
$lines = [];
$logger = new \Pratyangi\Support\Logger('debug', static function (string $l) use (&$lines): void {
    $lines[] = $l;
});
$app = new \Pratyangi\App(Helpers::config(['SMS_ENABLED' => 'false']), $logger, new FixedClock(), static function (): \PDO {
    throw new RuntimeException('database reached');
}, new \Pratyangi\Mail\NullMailer(), new \Pratyangi\Erp\MockErp(__DIR__ . '/fixtures/mock_erp.json', 'offer-else-retail', 'exclusive'), new \Pratyangi\Http\MemoryRateLimitStore());

$forms = [
    ['/login', '/api/v1/auth/login', ['email' => 'bot@example.com', 'password' => 'Saree2026']],
    ['/signup', '/api/v1/auth/signup', ['name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'Saree2026', 'acceptTerms' => true, 'adult' => true]],
    ['/forgot-password', '/api/v1/auth/password/forgot', ['email' => 'bot@example.com']],
];
foreach ($forms as [$page, $api, $body]) {
    $t->test($page . ': hidden off-screen field (tabindex -1, autocomplete off); filled = silent 200 + log, nothing done; empty = the real route', function () use ($t, $app, $page, $api, $body, &$lines): void {
        $html = $app->handle(Helpers::request('GET', $page))->body();
        $t->contains('<div class="pf_hp" aria-hidden="true"><label for="pf-hp-website">Website (leave empty)</label><input id="pf-hp-website" name="website" type="text" tabindex="-1" autocomplete="off" value=""/></div>', $html);
        $lines = [];
        $bot = $app->handle(Helpers::request('POST', $api, ['Origin' => Helpers::ORIGIN], $body + ['website' => 'http://spam.example']));
        $t->same([200, ['ok' => true]], [$bot->status(), $bot->decoded()], 'the bot sees a plain success');
        $t->same([], $bot->cookies(), 'no session cookie');
        $t->contains('spam.honeypot', implode("\n", $lines), 'logged');
        $human = $app->handle(Helpers::request('POST', $api, ['Origin' => Helpers::ORIGIN], $body + ['website' => '']));
        $t->ok($human->decoded() !== ['ok' => true], 'an empty field goes on to the real handler (status ' . $human->status() . ')');
    });
}
$t->test('site.css: the honeypot is off-screen, not display:none', function () use ($t): void {
    $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.css');
    $t->contains('.pf_hp { position: absolute !important; left: -10000px;', $css);
    $t->ok(!preg_match('/\.pf_hp\s*\{[^}]*display:\s*none/', $css));
});

exit($t->finish());
