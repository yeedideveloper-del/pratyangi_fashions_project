<?php
declare(strict_types=1);

// FIX2: daily error report, for cron: php tools/check_errors.php
// If error.log (LOG_DIR) got new lines since the last run, mails itsupport@pratyangi.com the count and the last 5 lines (e-mails,
// phone numbers and tokens masked). Nothing new = no mail. Prints the count only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

const TO = 'itsupport@pratyangi.com';
$config = Pratyangi\Config::load();
$found = Pratyangi\Support\ErrorCheck::scan($config->logDir . '/error.log', $config->logDir . '/.check_errors.pos');
echo 'new error lines: ' . $found['count'] . "\n";
if ($found['count'] > 0) {
    $text = $found['count'] . " new line(s) in error.log since the last check.\n\nLast " . count($found['last']) . ":\n" . implode("\n", $found['last']) . "\n";
    Pratyangi\App::create($config)->mailer()->send(TO, 'Pratyangi shop: ' . $found['count'] . ' new error(s)', $text);
}
