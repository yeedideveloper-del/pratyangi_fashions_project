<?php
declare(strict_types=1);

// The server health page: GET /server-check?key=<SERVER_CHECK_KEY>. Routed by App; it answers 404 (as if there were no such page) unless the
// key is set in the settings and matches. It reports yes/no and short fixed words only: never a password, key, host name, path or server reply.
use Pratyangi\Config;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;

return static function (Config $config, Request $request, \Closure $pdo): Response {
    $given = $request->query['key'] ?? '';
    if (!is_string($given) || !$config->serverCheckKeyMatches($given)) {
        return Response::json(['message' => 'Not found.'], 404);
    }
    $root = dirname(__DIR__);
    $yes = static fn (bool $ok): string => $ok ? 'ok' : 'FAIL';
    $checks = [];
    // FIX2: this page never answers 500; whatever throws becomes a red row (and one line in storage/logs/error.log)
    try {
    // public/version.txt is written into the zip by tools/build_deploy.ps1: first line = version, then date and summary
    $versionFile = $root . '/public/version.txt';
    $checks['version'] = (is_file($versionFile) ? trim(explode("\n", (string) file_get_contents($versionFile))[0]) : 'not a built version');
    $checks['config warnings'] = $config->warnings === [] ? 'ok' : 'WARN ' . implode('; ', $config->warnings);
    $checks['php'] = PHP_VERSION . ' ' . $yes(version_compare(PHP_VERSION, '8.1.0', '>='));
    $checks['php patched'] = $yes(\Pratyangi\Support\PhpPatch::ok(PHP_VERSION)) . ' (needs 8.3.36+, 8.4.27+ or 8.5.12+)';
    foreach (['pdo_mysql', 'openssl', 'mbstring', 'json', 'curl'] as $ext) {
        $checks['ext ' . $ext] = $yes(extension_loaded($ext));
    }
    // PX1: /img resizes pictures with GD; without it (or without WebP) pictures are sent at full size (cPanel: Select PHP Version > Extensions > gd)
    $checks['ext gd (picture resizing)'] = $yes(extension_loaded('gd'));
    $checks['gd webp'] = $yes(function_exists('imagewebp'));
    try {
        $pdo()->query('SELECT 1');
        $checks['database'] = 'ok';
    } catch (\Throwable) {
        $checks['database'] = 'FAIL (cannot connect: check DB_* in the settings file)';
    }
    // every table in sql/ALL_IN_ORDER.sql must exist; a migration is "missing" when a table its section creates is not there
    $sql = is_file($root . '/sql/ALL_IN_ORDER.sql') ? (string) file_get_contents($root . '/sql/ALL_IN_ORDER.sql') : '';
    if ($sql === '') {
        $checks['required tables'] = 'FAIL sql/ALL_IN_ORDER.sql not found';
    } elseif ($checks['database'] === 'ok') {
        $have = $pdo()->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $missing = [];
        $badMigrations = [];
        foreach (preg_split('/^-- ===== /m', $sql) ?: [] as $section) {
            if (preg_match('/^(\d+[a-z]?)_/', $section, $n) !== 1) {
                continue;
            }
            preg_match_all('/CREATE TABLE IF NOT EXISTS `([a-z_]+)`/', $section, $t);
            $lost = array_diff($t[1], $have);
            if ($lost !== []) {
                $missing = array_merge($missing, $lost);
                $badMigrations[] = $n[1];
            }
        }
        $checks['required tables'] = $missing === [] ? 'ok' : 'FAIL missing ' . implode(', ', array_unique($missing));
        // 009 only adds columns (no CREATE TABLE), so it is checked by its column
        $has009 = (int) $pdo()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'awb'")->fetchColumn() === 1;
        $badMigrations = $has009 ? $badMigrations : array_merge($badMigrations, ['009']);
        $checks['migrations'] = $badMigrations === [] ? 'ok' : 'FAIL missing ' . implode(', ', $badMigrations);
    } else {
        $checks['required tables'] = 'FAIL (no database)';
    }
    foreach (['storage', 'cache'] as $dir) {
        $checks['writable ' . $dir] = $yes(is_dir($root . '/' . $dir) && is_writable($root . '/' . $dir));
    }
    $checks['settings file outside public'] = $yes(is_file($root . '/config.local.php'));
    $checks['mail'] = $config->mailMode === 'smtp' ? ($config->smtpHost !== null && $config->smtpUser !== null && $config->smtpPassword() !== null ? 'smtp, settings present' : 'FAIL smtp settings missing') : 'mode ' . $config->mailMode;
    // SF20: key names only, never values
    $smsMissing = array_keys(array_filter(['SMS_API_URL' => $config->smsApiUrl, 'SMS_USERNAME' => $config->smsUsername, 'SMS_APIKEY' => $config->smsApiKey(), 'SMS_SENDER_ID' => $config->smsSenderId], static fn ($x) => trim((string) $x) === ''));
    $checks['sms'] = 'mode ' . $config->smsMode . ($config->smsEnabled ? '' : ' (SMS_ENABLED=false)') . ', ' . ($smsMissing === [] ? 'settings present' : 'missing: ' . implode(', ', $smsMissing));
    $checks['erp'] =$config->erpMode === 'http' ? ($config->erpBaseUrl !== null && $config->erpApiKey() !== null ? 'http, settings present' : 'FAIL erp settings missing') : 'mode ' . $config->erpMode;
    if ($config->erpMode === 'http' && $config->erpBaseUrl !== null) {
        // any answer at all (even 401/404) proves the server can reach the ERP; no key is sent
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 5, 'ignore_errors' => true]]);
        $checks['erp reachable'] = $yes(@file_get_contents(rtrim($config->erpBaseUrl, '/') . '/', false, $ctx) !== false || (isset($http_response_header) && $http_response_header !== []));
    }
    $checks['shiprocket login'] = $config->shiprocketLogin() !== null ? 'set' : 'not set'; // p12: set / not set only, never the values
    $checks['shiprocket pickup pin'] = $config->shiprocketPickupPin !== '' ? 'set' : 'not set';
    $checks['shipping flat / free from'] = ($config->shippingFlatPaise > 0 ? 'set' : 'not set') . ' / ' . ($config->freeShippingMinPaise > 0 ? 'set' : 'not set');
    $checks['staging'] = $config->staging ? 'true (noindex)' : 'false';
    $checks['payments / checkout'] = ($config->paymentsEnabled ? 'on' : 'off') . ' / ' . ($config->checkoutEnabled ? 'on' : 'off');
    } catch (\Throwable $e) {
        $where = get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        $checks['check stopped'] = 'FAIL ' . $where . ' (rows above ran; see storage/logs/error.log)';
        pf_log_fatal('server-check stopped: ' . $where); // no message text: a driver message can name hosts or users
    }
    // invalid UTF-8 in a value (a version.txt line) must not turn into a 500 either
    $response = Response::raw((string) json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), 'application/json; charset=utf-8');
    $response->setHeader('Cache-Control', 'no-store');
    return $response;
};
