<?php
declare(strict_types=1);

// Common start-up for the web entry point and for the test scripts. Nothing here reads a settings file.

mb_internal_encoding('UTF-8');
date_default_timezone_set('UTC');
// shortest exact float text in json_encode (11499.5 stays 11499.5)
ini_set('serialize_precision', '-1');
ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Pratyangi\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Warnings and notices become exceptions (so a silent failure cannot slip through); deprecations are only written to the PHP log.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
        error_log('php deprecation: ' . $message . ' in ' . basename($file) . ':' . $line);
        return true;
    }
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

// Last line of defence for anything thrown outside App::handle: a generic JSON 500, never the exception text.
/** FIX2: a crash before the app's logger exists still leaves one line in storage/logs/error.log (and the PHP log). Never secrets: class, file, line, setting names. */
function pf_log_fatal(string $reason): void
{
    error_log($reason);
    @file_put_contents(dirname(__DIR__) . '/storage/logs/error.log', gmdate('Y-m-d H:i:s') . ' UTC | error | fatal | ' . str_replace(["\r", "\n"], ' ', $reason) . "\n", FILE_APPEND | LOCK_EX);
}

set_exception_handler(static function (\Throwable $e): void {
    pf_log_fatal('uncaught ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo '{"message":"Something went wrong on our side. Please try again in a moment."}';
});
// PHP fatal errors (out of memory, a missing class file) skip both handlers above: still one line with the reason
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && ($err['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
        pf_log_fatal('php fatal: ' . $err['message'] . ' in ' . basename($err['file']) . ':' . $err['line']);
    }
});

/** SF24: a Figma model photo for a picture slot with no ERP photo (same slot = same photo). An ERP photo always wins; callers mark the img data-placeholder="1". */
function pf_placeholder_img(string $slot = ''): string
{
    return '/assets/figma/model-' . (crc32($slot) % 3 + 1) . '.webp';
}

/** SF24: the social networks in Figma order: [key, label]. */
function pf24_networks(): array
{
    return [['instagram', 'Instagram'], ['linkedin', 'LinkedIn'], ['x', 'Twitter'], ['youtube', 'YouTube'], ['facebook', 'Facebook']];
}

/** SF24: the network's home page while SHOP_SOCIAL_<NET> is empty (shortcut: generic pages, set the real profile links in config.local.php). */
function pf24_social_default(string $net): string
{
    return ['instagram' => 'https://www.instagram.com/', 'linkedin' => 'https://www.linkedin.com/', 'x' => 'https://x.com/', 'youtube' => 'https://www.youtube.com/', 'facebook' => 'https://www.facebook.com/'][$net] ?? '';
}
