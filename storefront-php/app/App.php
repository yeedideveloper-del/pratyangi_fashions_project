<?php
declare(strict_types=1);

namespace Pratyangi;

use Pratyangi\Address\AddressController;
use Pratyangi\Address\AddressRepo;
use Pratyangi\Auth\AccountService;
use Pratyangi\Auth\AuthController;
use Pratyangi\Auth\ConsentController;
use Pratyangi\Auth\ConsentRepo;
use Pratyangi\Auth\NumberController;
use Pratyangi\Auth\NumberVerification;
use Pratyangi\Auth\GoogleVerifier;
use Pratyangi\Auth\AuthService;
use Pratyangi\Auth\CustomerRepo;
use Pratyangi\Auth\OtpRepo;
use Pratyangi\Auth\OtpService;
use Pratyangi\Auth\PrivacyController;
use Pratyangi\Auth\PrivacyService;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Auth\TermsRepo;
use Pratyangi\Auth\TokenRepo;
use Pratyangi\Catalog\CatalogCache;
use Pratyangi\Catalog\CatalogController;
use Pratyangi\Catalog\CatalogService;
use Pratyangi\Catalog\ProductImage;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Erp\ErpPort;
use Pratyangi\Erp\MockErp;
use Pratyangi\Erp\NotConnectedErp;
use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Http\Cors;
use Pratyangi\Http\Csrf;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\RateLimiter;
use Pratyangi\Http\RateLimitStore;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Http\Router;
use Pratyangi\Mail\EventMail;
use Pratyangi\Mail\LogMailer;
use Pratyangi\Mail\Mailer;
use Pratyangi\Mail\NullMailer;
use Pratyangi\Mail\SmtpMailer;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Orders\StoredOrder; // SF4: was missing: the order-placed hook threw a TypeError (no confirmation email, no order SMS)
use Pratyangi\Payments\HttpRazorpay;
use Pratyangi\Shipping\ShippingClient;
use Pratyangi\Shipping\ShiprocketHttpClient;
use Pratyangi\Shipping\Geocoder;
use Pratyangi\Shipping\PincodeCheck;
use Pratyangi\Shipping\Shipments;
use Pratyangi\Payments\PaymentController;
use Pratyangi\Payments\PaymentService;
use Pratyangi\Reviews\ReviewRepo;
use Pratyangi\Web\ReviewPages;
use Pratyangi\Payments\RazorpayPort;
use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\LogSmsGateway;
use Pratyangi\Sms\SmsGateway;
use Pratyangi\Support\Clock;
use Pratyangi\Support\Logger;
use Pratyangi\Support\Text;
use Pratyangi\Web\AuthPages;
use Pratyangi\Web\CatalogLinks;
use Pratyangi\Web\CatalogPages;
use Pratyangi\Web\ImageEndpoint;
use Pratyangi\Views\ShopInfo;
use Pratyangi\Web\DemoPages;
use Pratyangi\Web\ErrorPages;
use Pratyangi\Web\LandingController;
use Pratyangi\Web\PolicyPages;
use Pratyangi\Web\ShopPages;
use Pratyangi\Web\StaticFiles;

/**
 * The application: wires the pieces, runs one request through them and returns a Response.
 * Order for /api/v1 (as in the Node API): preflight, body read, CSRF Origin check, route match, sign-in check, rate limit, handler.
 */
final class App
{
    private const SECURITY_HEADERS = [
        // what Node's helmet() sends by default
        'Content-Security-Policy' => "default-src 'self';base-uri 'self';font-src 'self' https: data:;form-action 'self';frame-ancestors 'self';img-src 'self' data: https://*.googleusercontent.com;object-src 'none';script-src 'self';script-src-attr 'none';style-src 'self' https: 'unsafe-inline';upgrade-insecure-requests",
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Origin-Agent-Cluster' => '?1',
        'Referrer-Policy' => 'no-referrer',
        'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
        'X-Content-Type-Options' => 'nosniff',
        'X-DNS-Prefetch-Control' => 'off',
        'X-Download-Options' => 'noopen',
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Permitted-Cross-Domain-Policies' => 'none',
        'X-XSS-Protection' => '0',
    ];

    private ?\PDO $pdo = null;
    private ?AuthService $auth = null;
    private Router $router;
    private Cors $cors;
    private Csrf $csrf;
    private RateLimiter $limiter;
    private CatalogController $catalog;
    private LandingController $landing;
    private StaticFiles $staticFiles;
    private AuthPages $authPages;
    private CatalogPages $catalogPages;
    private ImageEndpoint $images;
    private ShopPages $shopPages;
    private ?DemoPages $demoPages = null; // only with DEMO_UI=true
    private ?CatalogService $catalogService = null;
    /** @var array<string,string>|null */
    private ?array $mailPhotos = null;
    private ?ReviewPages $reviewPages = null; // SF32: only with REVIEWS_ENABLED=true
    private ?\Pratyangi\Web\AdminReviewPages $adminReviews = null; // REV-1: only with REVIEWS_ENABLED=true
    private PolicyPages $policyPages;
    private ?AuthController $authController = null;
    private ?PrivacyController $privacyController = null;
    private ?Geocoder $geocoder = null;
    private ?OtpService $otpService = null;
    private ?AccountService $accountService = null;
    private ?AddressRepo $addressRepo = null;
    private ?AddressController $addressController = null;
    private ?PaymentService $paymentService = null;
    private ?\Pratyangi\Shipping\Rates $rates = null; // v54
    private ?EventMail $eventMail = null;
    private string $csp;
    private PaymentController $payments;

    /**
     * @param \Closure():\PDO $pdoFactory called at most once, and only when a route needs the database
     * @param array<string,int> $rateLimitOverrides bucket => limit (tests)
     */
    public function __construct(
        private Config $config,
        private Logger $logger,
        private Clock $clock,
        private \Closure $pdoFactory,
        private Mailer $mailer,
        private ErpPort $erp,
        RateLimitStore $rateLimitStore,
        array $rateLimitOverrides = [],
        ?string $catalogCacheDir = null,
        private ?SmsGateway $sms = null,
        private ?RazorpayPort $razorpay = null,
        private ?GoogleVerifier $google = null, // tests give a fake; otherwise it is built from GOOGLE_CLIENT_ID
    ) {
        foreach ($config->warnings as $w) {
            $logger->warn($w);
        }
        $this->cors = new Cors($config->webOrigins);
        $this->csrf = new Csrf($config->webOrigins, $logger);
        $this->limiter = new RateLimiter($rateLimitStore, $clock, $logger, $rateLimitOverrides);
        $cache = new CatalogCache($catalogCacheDir ?? $config->catalogCacheDir, $config->catalogCacheSeconds, $clock, $logger, fn (array $old, array $new): int => $this->backInStock()->onRefresh($old, $new));
        $bannerDir = $catalogCacheDir ?? $config->catalogCacheDir;
        $catalogService = new CatalogService($erp, $cache, $logger, CatalogService::REFRESH_SECONDS, new CatalogCache($bannerDir === null ? null : $bannerDir . '/banners', $config->catalogCacheSeconds, $clock, $logger), $config->couponsEnabled ? new CatalogCache($bannerDir === null ? null : $bannerDir . '/coupons', $config->catalogCacheSeconds, $clock, $logger) : null, new CatalogCache($bannerDir === null ? null : $bannerDir . '/categories', $config->catalogCacheSeconds, $clock, $logger), new CatalogCache($bannerDir === null ? null : $bannerDir . '/sarees', $config->catalogCacheSeconds, $clock, $logger), new CatalogCache($bannerDir === null ? null : $bannerDir . '/homesections', 60, $clock, $logger));
        $this->catalog = new CatalogController($catalogService);
        $this->catalogService = $catalogService; // P3: order-mail photos
        CatalogLinks::init($catalogService);
        // the header's signed-in state reuses the phase 1 session lookup; the database is only reached when a pf_session cookie is sent
        $this->landing = new LandingController($catalogService, fn (string $token): ?array => $this->auth()->customerForToken($token), $logger,
            // SF22 Best Sellers: pieces per SKU in paid orders; no database or no orders = [] (the row then shows the newest products)
            function (): array {
                try {
                    $rows = $this->pdo()->query("SELECT SUBSTRING_INDEX(i.sku, '@', 1) AS s, SUM(i.quantity) AS n FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id WHERE o.paid_at IS NOT NULL GROUP BY s")->fetchAll(\PDO::FETCH_KEY_PAIR);
                    return array_map('intval', $rows ?: []);
                } catch (\Throwable) {
                    return [];
                }
            });
        $this->authPages = new AuthPages(fn (string $token): ?array => $this->auth()->customerForToken($token), $logger, $config->smsEnabled, $config->googleClientId);
        $this->catalogPages = new CatalogPages($catalogService, fn (string $token): ?array => $this->auth()->customerForToken($token), $logger, $config->erpMode !== 'off');
        // PX1: /img resizes only the catalogue's own pictures (or /assets/images); the cache lives in storage/ (outside public/)
        $this->images = new ImageEndpoint(dirname(__DIR__) . '/public', dirname(__DIR__) . '/storage/img-cache', static function () use ($catalogService): array {
            try {
                $page = $catalogService->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'];
            } catch (\Throwable) {
                $page = [];
            }
            // STORE16: every gallery photo and the banner pictures may be resized too (still only paths the ERP itself listed)
            try { // P5: a photo saved on an order line (016) stays viewable after the product leaves the catalogue; it was checked by CatalogMapper::verifiedImagePath when saved
                $saved = array_column($this->pdo()->query('SELECT DISTINCT image_path FROM shop_order_items WHERE image_path IS NOT NULL')->fetchAll(\PDO::FETCH_ASSOC), 'image_path');
            } catch (\Throwable) {
                $saved = [];
            }
            $paths = array_merge($saved, ...array_map(static fn (array $p): array => array_merge([(string) ($p['imagePath'] ?? '')], $p['images'] ?? [],
                // SF1b: every colour's photos too (only the cover colour is in images[]; the others were refused with 404)
                array_column(array_merge([], ...array_column($p['colours'] ?? [], 'photos')), 'url')), $page ?: [[]]));
            foreach ($catalogService->shopSarees()['tiles'] ?? [] as $s) {
                $paths[] = $s['image'];
            }
            foreach ($catalogService->banners() as $b) {
                array_push($paths, $b['imageDesktop'], $b['imageMobile']);
            }
            return array_values(array_unique(array_filter($paths)));
        }, $logger);
        $this->shopPages = new ShopPages($catalogService, fn (string $token): ?array => $this->auth()->customerForToken($token), $logger, fn (): AddressRepo => $this->addressRepo(), $config->smsEnabled, fn (): OrderRepo => new OrderRepo($this->pdo(), $clock), $config->demoUi,
            $config->otpPepper() === null ? null : hash_hmac('sha256', 'receipt-links', $config->otpPepper()), $config->returnWindowDays, fn (StoredOrder $o): StoredOrder => $this->trackOrder($o),
            $config->ordersOpen ? 'on' : ($config->paymentsEnabled ? 'closed' : ($config->demoUi ? 'demo' : 'off')), fn (): ?\Pratyangi\Orders\ReturnService => $this->returns());
        ProductImage::init($config->erpMode === 'http' ? $config->erpBaseUrl : null);
        // product pictures are loaded from the ERP's own address, so only that address is added to img-src
        $origin = ProductImage::origin();
        $this->csp = $origin === null ? self::SECURITY_HEADERS['Content-Security-Policy'] : str_replace("img-src 'self' data: https://*.googleusercontent.com", "img-src 'self' data: https://*.googleusercontent.com " . $origin, self::SECURITY_HEADERS['Content-Security-Policy']);
        if ($config->googleClientId !== null) {
            // Google Identity Services: its script, its button frame and its calls (and, below, a sign-in popup that keeps its opener)
            $this->csp = str_replace(["script-src 'self'", 'upgrade-insecure-requests'], ["script-src 'self' https://accounts.google.com/gsi/client", "frame-src https://accounts.google.com/gsi/;connect-src 'self' https://accounts.google.com/gsi/;upgrade-insecure-requests"], $this->csp);
        }
        if ($config->paymentsEnabled) {
            // UI7b: Razorpay Checkout = its script plus its payment frame (card / UPI details are typed there, never on this site)
            $this->csp = str_replace("script-src 'self'", "script-src 'self' https://checkout.razorpay.com", $this->csp);
            $this->csp = str_contains($this->csp, 'frame-src ') ? str_replace('frame-src ', 'frame-src https://api.razorpay.com ', $this->csp) : str_replace('upgrade-insecure-requests', 'frame-src https://api.razorpay.com;upgrade-insecure-requests', $this->csp);
        }
        if ($config->demoUi) {
            $this->demoPages = new DemoPages(fn (string $token): ?array => $this->auth()->customerForToken($token), $logger, $config->smsEnabled);
        }
        $this->shopPages->couponsOn = $config->couponsEnabled; // SF34
        $this->shopPages->couponList = static fn (): array => $catalogService->coupons(); // B2 (p9)
        if ($config->reviewsEnabled) { // SF32
            $this->reviewPages = new ReviewPages(fn (string $token): ?array => $this->auth()->customerForToken($token), fn (): ReviewRepo => new ReviewRepo($this->pdo()), $logger,
                static fn (): array => array_column($catalogService->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'], 'imagePath', 'sku')); // shortcut: first 2000 products only, the catalogue page has the same cap
            $this->shopPages->reviewsOn = true;
            $this->catalogPages->approvedReviews = fn (string $sku): array => (new ReviewRepo($this->pdo()))->approved($sku);
            \Pratyangi\Web\CatalogPages::useRatings(fn (): array => (new ReviewRepo($this->pdo()))->summaryBySku()); // REV-1: listing card stars
            $this->adminReviews = new \Pratyangi\Web\AdminReviewPages(fn (string $d): string => $config->notifyAdminSign($d), fn (string $k): bool => $config->notifyAdminKeyMatches($k),
                fn (): ReviewRepo => new ReviewRepo($this->pdo()), $logger);
        } else {
            \Pratyangi\Web\CatalogPages::useRatings(null);
        }
        ShopInfo::init($config); // the company details of the footer, the policy pages and the emails
        \Pratyangi\Orders\OrderCard::$codRefundText = $config->codRefundTextOn; // COD-1
        ShopInfo::$rates = fn (): array => $this->shippingRates()->get(); // v54: zone rates for the delivery texts
        $this->policyPages = new PolicyPages(fn (string $token): ?array => $this->auth()->customerForToken($token), $logger);
        $this->payments = new PaymentController($config->paymentsEnabled, $config->ordersOpen /* ERP1: no ERP order key = 503 checkout-disabled */, $config->smsEnabled, $config->razorpayMode(), fn (): PaymentService => $this->paymentService(), $config->orderOtp,
            fn (int $customerId, int $addressId): ?string => ($a = $this->addressRepo()->findById($customerId, $addressId)) === null ? '' : ($a->isGift ? null : $a->phone), // p20 A3: null = gift, receiver number gets no code
            fn (): NumberVerification => new NumberVerification($this->pdo(), $this->mobileOtpService(), $this->clock), $config->razorpayWebhookSecret());
        $this->payments->codEnabled = $config->codEnabled; // COD-1: the shop switch; the ERP's settings come with the shipping rates
        $this->payments->codSettings = fn (): ?array => $this->shippingRates()->cod();
        $this->payments->codPinOk = fn (string $pin, int $sarees): bool => $this->pincodeCheck()->codOk($pin, \Pratyangi\Shipping\Zones::parcel($this->shippingRates()->get(), max(1, $sarees))['weight']);
        if ($config->codEnabled && $config->smsEnabled && $config->ordersOpen) { // COD-1: the option is shown only when every check passes (the route checks again)
            $this->shopPages->codOffer = fn (\Pratyangi\Address\Address $a): ?array => !$a->isGift && ($c = $this->shippingRates()->cod()) !== null
                && ($this->payments->codPinOk)($a->pincode, 1) ? $c : null;
        }
        $this->staticFiles = new StaticFiles(dirname(__DIR__) . '/public/assets');
        $this->router = new Router();
        $this->routes();
    }

    /** Production wiring from the settings. */
    public static function create(Config $config): self
    {
        $clock = new Clock();
        $logger = new Logger($config->logLevel, $config->logDir, null, 'app', $config->appEnv, $clock);
        // one connection per request, shared by the rate limiter and the account code
        $pdo = null;
        $pdoFactory = static function () use ($config, &$pdo): \PDO {
            return $pdo ??= Db::connect($config);
        };

        if ($config->mailMode === 'log') {
            $mailer = new LogMailer($config->mailLogPath, $clock);
        } elseif ($config->smtpHost !== null) {
            $mailer = new SmtpMailer($config->smtpHost, $config->smtpPort, $config->smtpSecure, $config->smtpUser, $config->smtpPassword(), $config->mailFrom);
        } else {
            $mailer = new NullMailer();
        }

        $erp = match ($config->erpMode) {
            'http' => new ErpClient((string) $config->erpBaseUrl, (string) $config->erpApiKey(), $config->erpWarehouse, $config->erpPriceRule, $config->erpTaxMode, $config->erpTimeoutMs, $config->erpCaBundle, $logger, $config->erpOrderApiKey(), $config->orderSource),
            'mock' => new MockErp($config->erpMockFile, $config->erpPriceRule, $config->erpTaxMode),
            default => new NotConnectedErp(),
        };

        // mobile sign-in: without the pepper there is no gateway, and the two routes answer 503
        $sms = null;
        if ($config->otpPepper() !== null) {
            $sms = $config->smsMode === 'http'
                ? new HttpSmsGateway((string) $config->smsApiUrl, (string) $config->smsUsername, (string) $config->smsApiKey(), (string) $config->smsSenderId, 10, null, $config->smsHintTemplateId, $config->smsHintTemplateText, logger: $logger) // SMS2: the OTP text + DLT ID come from Sms\SmsTemplates
                : new LogSmsGateway($config->smsLogPath, $clock);
        }

        $razorpay = $config->paymentsEnabled
            ? new HttpRazorpay($config->razorpayBaseUrl, (string) $config->razorpayKeyId, (string) $config->razorpayKeySecret(), $config->razorpayTimeoutMs)
            : null;

        return new self($config, $logger, $clock, $pdoFactory, $mailer, $erp, new DbRateLimitStore($pdoFactory), [], null, $sms, $razorpay);
    }

    public function handle(Request $request): Response
    {
        $started = microtime(true);
        // NAV1: the header's bag / wishlist counts arrive finished ("<bag>.<wish>", digits only, written by site.js; anything else = 0)
        $counts = preg_match('/^(\d{1,3})\.(\d{1,3})$/', (string) $request->cookie('pf_counts'), $cm) === 1 ? ['bag' => (int) $cm[1], 'wish' => (int) $cm[2]] : ['bag' => 0, 'wish' => 0];
        \Pratyangi\Views\View::$counts = $counts;
        \Pratyangi\Views\View::$path = $request->path;
        $requestId = self::requestId($request);
        $this->logger->setRequestId($requestId);
        $context = new Context($request, $requestId, $this->config->trustProxy, function (Request $r): ?array {
            $token = $r->cookie(AuthController::COOKIE);
            // no cookie = signed out, without touching the database
            return ($token === null || $token === '') ? null : $this->auth()->customerForToken($token);
        });
        $reason = 'handler answered 5xx'; // FIX2: every 5xx log line names why
        try {
            $response = $this->dispatch($request, $context);
        } catch (ApiException $e) {
            $reason = 'ApiException ' . ($e->errorCode ?? $e->getMessage());
            $body = $e->body();
            if ($e->status === 429 && isset($context->headers['Retry-After'])) {
                $body['retryAfter'] = (int) $context->headers['Retry-After']; // same seconds as the header, for the countdown
            }
            $response = Response::json($body, $e->status);
        } catch (\Throwable $e) {
            $this->logger->channel('error')->exception('unhandled error: ' . $e->getMessage(), $e);
            $reason = get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
            $response = Response::json(['message' => ApiException::GENERIC_500], 500);
        }
        // browser pages get the branded HTML for a JSON error; /api/* keeps its JSON
        if (preg_match('#^/api(/|$)#', $request->path) !== 1 && str_starts_with((string) $response->header('Content-Type'), 'application/json') && in_array($response->status(), ErrorPages::statuses(), true)) {
            $response = ErrorPages::response($response->status());
        } elseif ($response->status() >= 400 && str_starts_with((string) $response->header('Content-Type'), 'text/html')) {
            $response->setHeader('X-Robots-Tag', 'noindex'); // page-level 404/503 (unknown product, products being updated)
        }
        foreach ($context->headers as $name => $value) {
            $response->setHeader($name, $value);
        }
        $this->cors->apply($request, $response);
        foreach (self::SECURITY_HEADERS as $name => $value) {
            $response->setHeader($name, $name === 'Content-Security-Policy' ? $this->csp : ($name === 'Cross-Origin-Opener-Policy' && $this->config->googleClientId !== null ? 'same-origin-allow-popups' : $value));
        }
        // pictures may be embedded by other sites: the logo in an email opened in a webmail page is loaded from here
        if (str_starts_with($request->path, '/assets/images/')) {
            $response->setHeader('Cross-Origin-Resource-Policy', 'cross-origin');
        }
        // On plain-http local runs "upgrade-insecure-requests" would turn the page's same-origin CSS/image requests into https and break them.
        if (!$this->config->isProduction && str_starts_with((string) $response->header('Content-Type'), 'text/html')) {
            $response->setHeader('Content-Security-Policy', str_replace(';upgrade-insecure-requests', '', $this->csp));
        }
        $response->setHeader('X-Request-Id', $requestId);
        if ($this->config->staging) {
            $response->setHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        // money and payment state are never cached, errors included
        if (str_starts_with((string) Router::apiPath($request->path), '/payments')) {
            $response->setHeader('Cache-Control', 'no-store');
        }

        $status = $response->status();
        if ($status >= 500) {
            $this->logger->channel('error')->error('5xx response', [
                'method' => $request->method,
                'path' => Router::normalise($request->path),
                'status' => $status,
                'reason' => $reason,
                'trace' => (new \Exception())->getTraceAsString(),
            ]);
        }
        $this->logger->log($status >= 500 ? 'error' : ($status >= 400 ? 'warn' : 'info'), 'request', [
            'method' => $request->method,
            'path' => Router::normalise($request->path),
            'status' => $status,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
        return $response;
    }

    private function dispatch(Request $request, Context $context): Response
    {
        $preflight = $this->cors->preflight($request);
        if ($preflight !== null) {
            return $preflight;
        }
        // like express.json: a bad or oversized body is refused before routing and before the CSRF check
        $request->jsonBody();

        if ($this->config->maintenance && !in_array($context->clientIp(), $this->config->maintenanceAllowIp, true) && !str_starts_with($request->path, '/assets/') && Router::normalise($request->path) !== '/health' && Router::normalise($request->path) !== '/api/v1/payments/razorpay/webhook') { // P7: Razorpay must reach the webhook during a deploy
            throw ApiException::unavailable("We'll be right back. The shop is being updated.");
        }
        if (($request->method === 'GET' || $request->method === 'HEAD') && Router::normalise($request->path) === '/health') {
            return Response::json(['ok' => true]);
        }
        // the web pages and their static files (GET/HEAD only; anything else outside /api/v1 stays a 404)
        if ($request->method === 'GET' || $request->method === 'HEAD') {
            $page = $this->webPage($request);
            if ($page !== null) {
                return $page;
            }
        }
        $apiPath = Router::apiPath($request->path);
        if ($apiPath === null) {
            throw ApiException::notFound();
        }
        if ($apiPath !== '/payments/razorpay/webhook') { // SF4: Razorpay's server has no origin; the signature is its check
            $this->csrf->check($request); // before the session lookup, so 403 comes before 401
        }
        $route = $this->router->find($request->method, $apiPath);
        if ($route === null) {
            throw ApiException::notFound();
        }
        if ($route['auth'] && $context->customer() === null) {
            throw ApiException::unauthorized();
        }
        // GOLIVE1: payment start and coupon checks are counted per signed-in customer (client address when there is none)
        $perCustomer = in_array($route['bucket'], ['payment_order', 'coupon'], true);
        $subject = $perCustomer && $context->customer() !== null ? 'customer:' . (int) $context->customer()['id'] : \Pratyangi\Http\RateLimiter::ipSubject($context->clientIp());
        if ($route['bucket'] !== null) {
            try {
                $perCustomer ? $this->limiter->consumeSubject($route['bucket'], $subject, $context) : $this->limiter->consume($route['bucket'], $context->clientIp(), $context);
            } catch (ApiException $e) {
                if ($route['bucket'] === 'otp_ip') {
                    $masked = null;
                    try {
                        $body = $request->jsonBody();
                        if (is_array($body) && isset($body['mobile']) && is_string($body['mobile'])) {
                            $norm = \Pratyangi\Auth\Mobile::normalise($body['mobile']);
                            if ($norm !== null) {
                                $masked = \Pratyangi\Auth\Mobile::mask($norm);
                            }
                        }
                    } catch (\Throwable) {
                    }
                    $this->logger->channel('auth')->warn('otp request rejected', [
                        'channel' => 'mobile',
                        'reason' => 'ip_limit',
                        'mobile' => $masked,
                        'outcome' => 'rejected',
                    ]);
                }
                throw $e;
            }
        }
        if (!$perCustomer) {
            return ($route['handler'])($request, $context, ...($route['params'] ?? []));
        }
        // GOLIVE1: an attempt that failed (4xx refusal, 5xx, ERP/stock/pincode problem) does not use up the allowance;
        // a coupon code the shop rejected still counts, so codes cannot be guessed for free
        try {
            $response = ($route['handler'])($request, $context, ...($route['params'] ?? []));
        } catch (\Throwable $e) {
            $rejectedCode = $e instanceof ApiException && $e->status < 500 && $e->field === 'coupon' && !str_starts_with($e->getMessage(), 'Offers are not available');
            if (!$rejectedCode) {
                $this->limiter->giveBack($route['bucket'], $subject);
            }
            throw $e;
        }
        // a payment start counts only when it made a NEW order (201): the confirming screen re-posts the same key every 5 s (200 replays)
        if ($response->status() >= 400 || ($route['bucket'] === 'payment_order' && $response->status() !== 201)) {
            $this->limiter->giveBack($route['bucket'], $subject);
        }
        return $response;
    }

    private function webPage(Request $request): ?Response
    {
        $path = Router::normalise($request->path);
        if ($path === '/') {
            return $this->landing->home($request->cookie(AuthController::COOKIE));
        }
        if ($path === '/img' && in_array($request->method, ['GET', 'HEAD'], true)) {
            return $this->images->handle($request);
        }
        // UI7b: order detail / cancel / return (owner only) and the payment receipt link
        if (preg_match('#^/account/orders/([a-z0-9-]{4,24})/invoice$#', $path, $m) === 1 && in_array($request->method, ['GET', 'HEAD'], true)) {
            return $this->invoiceDownload($request, strtoupper($m[1]));
        }
        if (preg_match('#^/account/orders/([a-z0-9-]{4,24})(?:/(cancel|return))?$#', $path, $m) === 1) { // $path is lower-cased; order numbers are upper case
            return $this->shopPages->order($request, strtoupper($m[1]), $m[2] ?? '');
        }
        if ($path === '/i') {
            return $this->shopPages->receipt($request);
        }
        if ($path === '/server-check') {
            // tools/server_check.php (shipped with the app) answers it; it refuses unless SERVER_CHECK_KEY is set and matches
            return (require dirname(__DIR__) . '/tools/server_check.php')($this->config, $request, fn (): \PDO => ($this->pdoFactory)());
        }
        if ($path === '/auth' || str_starts_with($path, '/auth/')) {
            // the sign-in calls live under /api/v1/auth; a browser that lands on /auth... (an old link, a Google hand-back) goes to the sign-in page, not a 404
            return Response::html('', 302)->setHeader('Location', '/login')->setHeader('Cache-Control', 'no-store');
        }
        if ($path === '/soon') {
            return $this->landing->soon();
        }
        if ($path === '/robots.txt') {
            $text = $this->config->staging ? "User-agent: *\nDisallow: /\n" : "User-agent: *\nAllow: /\nSitemap: " . $this->config->webUrl . "/sitemap.xml\n";
            return Response::raw($text, 'text/plain; charset=utf-8');
        }
        if ($path === '/sitemap.xml') {
            // shortcut: fixed pages only (no product or collection URLs), upgrade when the catalogue should be indexed
            $urls = array_merge(['/', '/new-arrivals'], array_keys(PolicyPages::paths()));
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
            foreach ($urls as $u) {
                $xml .= '<url><loc>' . htmlspecialchars($this->config->webUrl . ($u === '/' ? '/' : $u), ENT_XML1) . "</loc></url>\n";
            }
            return Response::raw($xml . "</urlset>\n", 'application/xml; charset=utf-8');
        }
        if ($path === '/checkout/review' && ($this->demoPages === null || $this->config->paymentsEnabled)) { // SF35/36: the real step 3; the DEMO_UI preview keeps it only while payments are off
            return $this->shopPages->review($request);
        }
        if ($this->adminReviews !== null && $path === '/admin/reviews') { // REV-1: HTTPS only (this machine excepted)
            return $request->https || in_array($request->clientIp($this->config->trustProxy), ['127.0.0.1', '::1'], true) ? $this->adminReviews->page($request, $this->clock->now()) : Response::html('HTTPS only.', 403);
        }
        if ($this->reviewPages !== null && ReviewPages::owns($path)) { // SF32: before the preview, so real reviews win over DEMO_UI
            return $this->reviewPages->handle($request, $path);
        }
        if ($this->demoPages !== null && ($demo = $this->demoPages->handle($request, $path)) !== null) {
            return $demo;
        }
        if (isset(PolicyPages::paths()[$path])) {
            return $this->policyPages->show($request, PolicyPages::paths()[$path]);
        }
        if (preg_match('#^/p/([A-Za-z0-9_-]{6})$#D', $path, $m) === 1) { // p19: SMS short link
            $to = \Pratyangi\Web\CatalogLinks::fromShortCode($m[1]);
            if ($to !== null) {
                return Response::html('', 301)->setHeader('Location', $to);
            }
        }
        if (str_starts_with($path, '/collection/')) {
            return $this->catalogPages->newArrivals($request, substr($path, 12));
        }
        // the catalogue pages and the sign-in pages (same paths as the web app); the bag, checkout and account pages; the orders page is still the coming page
        switch ($path) {
            case '/new-arrivals':
                return $this->catalogPages->newArrivals($request);
            case '/wishlist':
                return $this->catalogPages->wishlist($request);
            case '/search':
                return $this->catalogPages->search($request);
            case '/product':
                return $this->catalogPages->product($request);
            case '/login':
                return $this->authPages->login($request);
            case '/signup':
                return $this->authPages->signup($request);
            case '/forgot-password':
                return $this->authPages->forgot($request);
            case '/verify-email':
                return $this->authPages->verify($request);
            case '/account-help':
                return $this->authPages->help($request);
            case '/about':
                return $this->shopPages->about($request);
            case '/bag':
                return $this->shopPages->bag($request);
            case '/checkout':
                return $this->shopPages->checkout($request);
            case '/account':
                return $this->shopPages->account($request);
            case '/account/photo':
                return $this->shopPages->photo($request);
            case '/account/orders':
            case '/account/addresses':
            case '/account/notifications':
            case '/account/payments':
            case '/account/reviews':
            case '/account/membership':
            case '/account/help':
            case '/account/privacy':
                return $this->shopPages->account($request, substr($path, 9));
        }
        // not lower-cased: file names are case-sensitive
        if (str_starts_with($request->path, '/assets/')) {
            return $this->staticFiles->serve($request->path, isset($request->query['v']));
        }
        return null;
    }

    private function routes(): void
    {
        $auth = fn (): AuthController => $this->authController();
        $address = fn (): AddressController => $this->addressController();
        $consent = fn (): ConsentController => new ConsentController(new ConsentRepo($this->pdo()));
        $numbers = fn (): NumberController => new NumberController(new NumberVerification($this->pdo(), $this->mobileOtpService(), $this->clock), $this->config->orderOtp !== 'always', $this->config->smsMode === 'http');
        $r = $this->router;
        // mobile codes are off until SMS_ENABLED=true (the SMS template is approved): the same 503 on every mobile route
        $sms = fn (\Closure $handler): \Closure => function (Request $q, Context $c) use ($handler): Response {
            if (!$this->config->smsEnabled) {
                throw ApiException::unavailable("We can't send codes right now");
            }
            return $handler($q, $c);
        };
        // SEO37 honeypot: a filled hidden "website" field = a bot. Nothing is done, the log says so, and the bot gets a plain 200.
        $hp = fn (\Closure $handler): \Closure => function (Request $q, Context $c) use ($handler): Response {
            $body = $q->jsonBody();
            if (is_array($body) && is_string($body['website'] ?? null) && trim($body['website']) !== '') {
                $this->logger->channel('auth')->warn('spam.honeypot', ['path' => $q->path]);
                return Response::json(['ok' => true]);
            }
            return $handler($q, $c);
        };
        $r->add('GET', '/health', static fn (Request $q, Context $c): Response => Response::json(['ok' => true]));
        $r->add('POST', '/auth/signup', $hp(fn (Request $q, Context $c): Response => $auth()->signup($q, $c)), 'signup');
        $r->add('POST', '/auth/login', $hp(fn (Request $q, Context $c): Response => $auth()->login($q, $c)), 'login');
        $r->add('POST', '/auth/google', fn (Request $q, Context $c): Response => $auth()->google($q, $c), 'google');
        // PHP-only additions (docs/API_CONTRACT.md, "PHP-only additions")
        $r->add('POST', '/auth/otp/request', $sms(fn (Request $q, Context $c): Response => $auth()->otpRequest($q, $c)), 'otp_ip');
        $r->add('POST', '/auth/otp/verify', $sms(fn (Request $q, Context $c): Response => $auth()->otpVerify($q, $c)), 'otp_verify');
        $r->add('POST', '/auth/otp/signup/request', $sms(fn (Request $q, Context $c): Response => $auth()->otpRequest($q, $c, 'signup')), 'otp_ip');
        $r->add('POST', '/auth/otp/signup/verify', $sms(fn (Request $q, Context $c): Response => $auth()->otpVerify($q, $c, 'signup')), 'otp_verify');
        $r->add('POST', '/auth/account-help/sms', $sms(fn (Request $q, Context $c): Response => $auth()->helpSms($q, $c)), 'otp_ip');
        $r->add('POST', '/auth/logout',fn (Request $q, Context $c): Response => $auth()->logout($q, $c));
        $r->add('GET', '/auth/me', fn (Request $q, Context $c): Response => $auth()->me($q, $c));
        // email verification: {token} is the old link (no sign-in needed), {code} is the 6-digit code of the signed-in customer; resend sends a code
        $r->add('POST', '/auth/email/verify', fn (Request $q, Context $c): Response => $auth()->verifyEmail($q, $c), 'verify');
        $r->add('POST', '/auth/email/resend', fn (Request $q, Context $c): Response => $auth()->resend($q, $c), 'verify', true);
        // adding a mobile number or an email to the signed-in account, and the account's name
        $r->add('POST', '/auth/mobile/request', $sms(fn (Request $q, Context $c): Response => $auth()->mobileRequest($q, $c)), 'otp_ip', true);
        $r->add('POST', '/auth/mobile/verify', $sms(fn (Request $q, Context $c): Response => $auth()->mobileVerify($q, $c)), 'otp_verify', true);
        $r->add('POST', '/auth/email/link/request', fn (Request $q, Context $c): Response => $auth()->emailLinkRequest($q, $c), 'otp_ip', true);
        $r->add('POST', '/auth/email/link/verify', fn (Request $q, Context $c): Response => $auth()->emailLinkVerify($q, $c), 'otp_verify', true);
        $r->add('POST', '/auth/profile/name', fn (Request $q, Context $c): Response => $auth()->profileName($q, $c), null, true);
        $r->add('POST', '/auth/profile/photo', fn (Request $q, Context $c): Response => $auth()->profilePhoto($q, $c), 'photo', true);
        $r->add('DELETE', '/auth/profile/photo', fn (Request $q, Context $c): Response => $auth()->profilePhotoRemove($q, $c), 'photo', true);
        $r->add('POST', '/auth/password/forgot', $hp(fn (Request $q, Context $c): Response => $auth()->forgot($q, $c)), 'reset');
        $r->add('POST', '/auth/password/reset', fn (Request $q, Context $c): Response => $auth()->reset($q, $c));
        // p11b C4: "Notify me" for a sold-out product / colour
        $r->add('POST', '/catalog/notify', function (Request $q, Context $c): Response {
            $b = $q->jsonBody();
            // v54g: email OR mobile (exactly one is used; mobile rows get an SMS later, after DLT)
            $email = $mobile = null;
            if (trim((string) ($b['mobile'] ?? '')) !== '') {
                [$mobile, $err] = \Pratyangi\Auth\Validator::mobile($b['mobile']);
                if ($mobile === null) {
                    throw new ApiException(422, (string) $err, 'mobile');
                }
            } else {
                [$email, $err] = \Pratyangi\Auth\Validator::email($b['email'] ?? null);
                if ($email === null) {
                    throw new ApiException(422, (string) $err, 'email');
                }
            }
            $sku = $b['sku'] ?? null;
            $cid = $b['colourId'] ?? 0;
            if (!is_string($sku) || preg_match('/^[A-Za-z0-9._\-]{1,80}$/D', $sku) !== 1 || !is_int($cid) || $cid < 0) {
                throw new ApiException(422, 'This product is not available.', 'sku');
            }
            $found = null;
            foreach ($this->catalogService->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] as $p) {
                if ((string) $p['sku'] === $sku) { $found = $p; break; }
            }
            $this->backInStock()->subscribe($email, $mobile, $found, $cid);
            return Response::json(['ok' => true], 201)->setHeader('Cache-Control', 'no-store');
        }, 'notify');
        // v54g: read-only Notify me list for the ERP. HTTPS only, Authorization: Bearer NOTIFY_ADMIN_KEY, rate limited; ?status=pending|notified
        $r->add('GET', '/admin/notify-requests', function (Request $q, Context $c): Response {
            if (!$q->https && !in_array($c->clientIp(), ['127.0.0.1', '::1'], true)) {
                throw new ApiException(403, 'HTTPS only.');
            }
            $given = preg_match('/^Bearer\s+(\S+)$/D', (string) $q->header('authorization'), $m) === 1 ? $m[1] : '';
            if (!$this->config->notifyAdminKeyMatches($given)) {
                throw new ApiException(401, 'Not authorised.');
            }
            $st = $q->query['status'] ?? null;
            return Response::json(['ok' => true] + $this->backInStock()->adminList(in_array($st, ['pending', 'notified'], true) ? $st : null))->setHeader('Cache-Control', 'no-store');
        }, 'notifyAdmin');
        // EP4g: the PFO tax invoice PDF of one paid order for ERP staff (same PDF + number as the customer's download). Same key and checks as above.
        $r->add('GET', '/admin/orders/:orderno/invoice', function (Request $q, Context $c, string $orderNo): Response {
            if (!$q->https && !in_array($c->clientIp(), ['127.0.0.1', '::1'], true)) {
                throw new ApiException(403, 'HTTPS only.');
            }
            $given = preg_match('/^Bearer\s+(\S+)$/D', (string) $q->header('authorization'), $m) === 1 ? $m[1] : '';
            if (!$this->config->notifyAdminKeyMatches($given)) {
                throw new ApiException(401, 'Not authorised.');
            }
            $o = (new OrderRepo($this->pdo(), $this->clock))->findPaidByOrderNo(strtoupper($orderNo)) ?? throw ApiException::notFound('Order not found.');
            $inv = \Pratyangi\Orders\Invoice::assign($this->pdo(), $o->id, $this->clock->now());
            return Response::raw(\Pratyangi\Orders\InvoicePdf::render($o, $inv), 'application/pdf')->setHeader('Content-Disposition', 'attachment; filename="' . str_replace('/', '-', $inv['no']) . '.pdf"')->setHeader('Cache-Control', 'private, no-store');
        }, 'notifyAdmin');
        // p23e: newsletter sign-up from the home page (CSRF + rate limit by the router, honeypot "website" by $hp). A repeat email = 200 "already", a new one = 201.
        $r->add('POST', '/newsletter/subscribe', $hp(function (Request $q, Context $c): Response {
            [$email, $err] = \Pratyangi\Auth\Validator::email($q->jsonBody()['email'] ?? null);
            if ($email === null) {
                throw new ApiException(422, (string) $err, 'email');
            }
            // shortcut: unsalted sha256 of the address (not reversible in practice for a list this size); add a secret key when the list is used for mail
            $st = $this->pdo()->prepare("INSERT IGNORE INTO newsletter_subscribers (email, ip_hash, source) VALUES (?, ?, 'home')");
            $st->execute([$email, hash('sha256', $c->clientIp())]);
            $new = $st->rowCount() === 1;
            return Response::json(['ok' => true, 'already' => !$new], $new ? 201 : 200)->setHeader('Cache-Control', 'no-store');
        }), 'newsletter');
        // p26: AI try-on (flag on): status (tries left) and the try itself (raw photo bytes in the body, ?sku= and ?consent=1). Signed-in customers only; nothing image-shaped is stored or logged.
        if ($this->config->aiTryOnEnabled) {
            $tryon = function (): \Pratyangi\Tryon\TryonService {
                $cfg = $this->config;
                return new \Pratyangi\Tryon\TryonService(fn (): \PDO => $this->pdo(), $this->tryonTransport ?? \Closure::fromCallable([\Pratyangi\Tryon\TryonService::class, 'curl']), $this->tryonFetch ?? \Closure::fromCallable([\Pratyangi\Tryon\TryonService::class, 'fetchImage']),
                    function (string $sku): ?array {
                        foreach ($this->catalogService->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] as $p) {
                            if ((string) $p['sku'] === $sku && ($p['inStock'] ?? false) && ($p['imagePath'] ?? '') !== '') {
                                return ['sku' => $sku, 'imageUrl' => \Pratyangi\Catalog\ProductImage::url($p['imagePath'])];
                            }
                        }
                        return null;
                    }, $cfg->openaiKey, $cfg->openaiModel, $cfg->tryonQuality, $cfg->tryonFreeTries, $cfg->tryonDailyLimit, $this->logger);
            };
            $r->add('GET', '/tryon/status', fn (Request $q, Context $c): Response => Response::json($tryon()->status((int) $c->customer()['id']))->setHeader('Cache-Control', 'no-store'), null, true);
            $r->add('POST', '/tryon', function (Request $q, Context $c) use ($tryon): Response {
                if (($q->query['consent'] ?? '') !== '1') {
                    throw new ApiException(422, 'Please tick the box to agree.', 'consent', errorCode: 'TRYON_CONSENT');
                }
                if ($q->bodyTruncated) {
                    throw new ApiException(413, 'Please use a photo up to 10 MB.', 'photo', errorCode: 'TRYON_BAD_PHOTO');
                }
                $sku = is_string($q->query['sku'] ?? null) ? $q->query['sku'] : '';
                return Response::json($tryon()->run((int) $c->customer()['id'], $sku, $q->rawBody))->setHeader('Cache-Control', 'no-store');
            }, 'tryon', true);
        }
        $r->add('GET', '/catalog/products', fn (Request $q, Context $c): Response => $this->catalog->products($q, $c), 'catalog');
        // DL1 / p12: delivery check by pincode (Shiprocket, cached 24 h); not set or down = "Ships across India", never an error
        $r->add('GET', '/pincode/:pin', fn (Request $q, Context $c, string $pin): Response => Response::json($this->pincodeFill($q, $this->pincodeCheck()->check($pin, \Pratyangi\Shipping\Zones::parcel($this->shippingRates()->get(), 1)["weight"])))->setHeader('Cache-Control', 'no-store'), 'catalog');
        // FIX2: "Use my location" on the address form: the position goes in the POST body (never a URL or a log), the answer is the address only
        $r->add('POST', '/geo/reverse', fn (Request $q, Context $c): Response => $this->geoReverse($q), 'geo', true);

        // Address book (docs/API_CONTRACT.md section 2.4)
        $r->add('GET', '/addresses', fn (Request $q, Context $c): Response => $address()->list($q, $c), null, true);
        $r->add('POST', '/addresses', fn (Request $q, Context $c): Response => $address()->create($q, $c), null, true);
        $r->add('PUT', '/addresses/:id', fn (Request $q, Context $c, string $id): Response => $address()->update($q, $c, $id), null, true);
        $r->add('DELETE', '/addresses/:id', fn (Request $q, Context $c, string $id): Response => $address()->delete($q, $c, $id), null, true);
        $r->add('POST', '/addresses/:id/default', fn (Request $q, Context $c, string $id): Response => $address()->setDefault($q, $c, $id), null, true);

        // SF32: reviews of delivered sarees (REVIEWS_ENABLED); the repo checks owner + delivered + one per order item
        if ($this->config->reviewsEnabled) {
            $me = static function (Context $c): int {
                $row = $c->customer();
                if ($row === null) {
                    throw ApiException::unauthorized();
                }
                return (int) $row['id'];
            };
            $r->add('POST', '/reviews', function (Request $q, Context $c) use ($me): Response {
                $b = $q->jsonBody();
                $id = (new ReviewRepo($this->pdo()))->save($me($c), is_int($b['orderItemId'] ?? null) ? $b['orderItemId'] : 0, $b['stars'] ?? null, $b['text'] ?? '');
                return Response::json(['id' => $id, 'status' => 'pending']);
            }, null, true);
            $r->add('DELETE', '/reviews/:id', function (Request $q, Context $c, string $id) use ($me): Response {
                if (preg_match('/^\d{1,9}$/D', $id) !== 1 || !(new ReviewRepo($this->pdo()))->delete($me($c), (int) $id)) {
                    throw ApiException::notFound('We could not find that review.');
                }
                return Response::json(['ok' => true]);
            }, null, true);
            // REV-1: the moderation page's sign-in and actions (NOTIFY_ADMIN_KEY; the Origin check above is the CSRF guard; rate limited like the other admin routes)
            $httpsOnly = function (Request $q, Context $c): void {
                if (!$q->https && !in_array($c->clientIp(), ['127.0.0.1', '::1'], true)) {
                    throw new ApiException(403, 'HTTPS only.');
                }
            };
            $r->add('POST', '/admin/session', function (Request $q, Context $c) use ($httpsOnly): Response {
                $httpsOnly($q, $c);
                return $this->adminReviews->login($q->jsonBody(), $this->clock->now(), $q->https);
            }, 'notifyAdmin');
            $r->add('POST', '/admin/reviews/:id', function (Request $q, Context $c, string $id) use ($httpsOnly): Response {
                $httpsOnly($q, $c);
                return $this->adminReviews->moderate($q, $this->clock->now(), $id, $q->jsonBody());
            }, 'notifyAdmin');
        }

        // PHP-only: marketing consent per channel, and a code to a delivery number (docs/API_CONTRACT.md 11.7)
        $privacy = fn (): PrivacyController => $this->privacyController ??= new PrivacyController(fn (): PrivacyService => $this->privacyService(), $this->config->isProduction);
        $r->add('GET', '/account/export', fn (Request $q, Context $c): Response => $privacy()->export($q, $c), 'privacy', true);
        $r->add('POST', '/account/delete/request', fn (Request $q, Context $c): Response => $privacy()->deleteRequest($q, $c), 'privacy', true);
        $r->add('POST', '/account/delete/confirm', fn (Request $q, Context $c): Response => $privacy()->deleteConfirm($q, $c), 'otp_verify', true);
        $r->add('GET', '/consent', fn (Request $q, Context $c): Response => $consent()->show($q, $c), null, true);
        $r->add('PUT', '/consent', fn (Request $q, Context $c): Response => $consent()->update($q, $c), null, true);
        $r->add('POST', '/numbers/otp/request', $sms(fn (Request $q, Context $c): Response => $numbers()->request($q, $c)), 'otp_ip', true);
        $r->add('POST', '/numbers/otp/verify', $sms(fn (Request $q, Context $c): Response => $numbers()->verify($q, $c)), 'otp_verify', true);

        // Online payment with Razorpay (section 2.6). COD-1: cash on delivery is POST /orders/cod, only with COD_ENABLED=true.
        $r->add('GET', '/payments/config', fn (Request $q, Context $c): Response => $this->payments->config($q, $c));
        if ($this->config->couponsEnabled) { // SF34: a quote only; the real check is inside the payment start
            $r->add('POST', '/checkout/coupon', function (Request $q, Context $c): Response {
                $customer = $c->customer() ?? throw ApiException::unauthorized();
                $b = $q->jsonBody();
                $lines = is_array($b['lines'] ?? null) ? $b['lines'] : [];
                $clean = [];
                foreach ($lines as $l) {
                    if (is_array($l) && is_string($l['sku'] ?? null) && is_int($l['quantity'] ?? null) && $l['quantity'] >= 1 && $l['quantity'] <= 10) {
                        $clean[] = ['sku' => $l['sku'], 'quantity' => $l['quantity']];
                    }
                }
                if ($clean === [] || count($clean) > 50) {
                    throw new ApiException(422, 'Your bag is empty.', 'lines');
                }
                $priced = \Pratyangi\Orders\OrderPricer::price($this->erp, $clean);
                $quote = (new \Pratyangi\Coupons\Coupons($this->erp instanceof \Pratyangi\Erp\ErpClient ? $this->erp : null))->quote($clean, (string) ($customer['phone'] ?? ''), (string) ($customer['email'] ?? ''), $b['coupon'] ?? null, $priced['itemsTotalPaise']);
                return Response::json(['code' => $quote['code'], 'discount' => $quote['discountPaise'] / 100, 'total' => ($priced['itemsTotalPaise'] - $quote['discountPaise']) / 100]);
            }, 'coupon', true); // GOLIVE1: own bucket (it shared payment_order before)
        }
        // EP4f: a return request for one of the signed-in customer's orders. Every attempt counts (5 per customer per hour), failed ones too.
        $r->add('POST', '/orders/:orderno/returns', function (Request $q, Context $c, string $orderNo): Response {
            $customer = $c->customer() ?? throw ApiException::unauthorized();
            $this->limiter->consumeSubject('return_request', 'customer:' . (int) $customer['id'], $c);
            $b = $q->jsonBody();
            if (($b['photosOnWhatsapp'] ?? null) !== true) {
                throw new ApiException(422, 'Please tick the box to confirm you will send the photos on WhatsApp.', 'photosOnWhatsapp');
            }
            $returns = $this->returns() ?? throw new ApiException(503, \Pratyangi\Orders\ReturnService::MSG_FAILED);
            return Response::json($returns->create((int) $customer['id'], strtoupper($orderNo), $b['itemIds'] ?? null, is_string($b['reason'] ?? null) ? $b['reason'] : '', is_string($b['note'] ?? null) ? $b['note'] : ''), 201);
        }, null, true);
        $r->add('POST', '/payments/razorpay/order', fn (Request $q, Context $c): Response => $this->payments->start($q, $c), 'payment_order', true);
        if ($this->config->codEnabled) { // COD-1: cash on delivery (OTP to the delivery mobile, ERP order at once); same per-customer bucket as Pay
            $r->add('POST', '/orders/cod', fn (Request $q, Context $c): Response => $this->payments->startCod($q, $c), 'payment_order', true);
        }
        $r->add('POST', '/payments/razorpay/verify', fn (Request $q, Context $c): Response => $this->payments->verify($q, $c), 'payment_verify', true);
        $r->add('POST', '/payments/razorpay/webhook', fn (Request $q, Context $c): Response => $this->payments->webhook($q, $c)); // SF4
        $r->add('POST', '/payments/razorpay/failed', fn (Request $q, Context $c): Response => $this->payments->failed($q, $c), 'payment_verify', true); // SF3
    }

    /** EP4f: returns need the real ERP client (ERP_MODE=http with an order key); null = returns are off (mock/not connected ERP). */
    private function returns(): ?\Pratyangi\Orders\ReturnService
    {
        return $this->erp instanceof \Pratyangi\Erp\ErpClient ? \Pratyangi\Orders\ReturnService::fromRepo(new OrderRepo($this->pdo(), $this->clock), $this->erp) : null;
    }

    /** p26: tests replace the OpenAI call and the saree-picture read with fakes. */
    public ?\Closure $tryonTransport = null;
    public ?\Closure $tryonFetch = null;

    private function pdo(): \PDO
    {
        return $this->pdo ??= ($this->pdoFactory)();
    }

    private function auth(): AuthService
    {
        return $this->auth ??= new AuthService(
            $this->pdo(),
            new CustomerRepo($this->pdo()),
            new SessionRepo($this->pdo()),
            new TokenRepo($this->pdo()),
            $this->config->sessionDays,
            $this->clock,
            $this->logger,
            $this->eventMail(),
        );
    }

    /** The account and order emails, each sent once per event (claims live in shop_mail_events). */
    private ?\Pratyangi\Catalog\BackInStock $backInStock = null;

    public function backInStock(): \Pratyangi\Catalog\BackInStock
    {
        return $this->backInStock ??= new \Pratyangi\Catalog\BackInStock(fn (): \PDO => $this->pdo(), fn (): EventMail => $this->eventMail(), $this->logger,
            fn (int $id, string $mobile, array $vars): bool => $this->guardedSms($mobile, 'PF_BACK_IN_STOCK2', 'sms_bis:' . $id, $vars, 'alert ' . $id)); // SMS-BIS-1
    }

    /** BIS-1b: cron: the catalogue (cached copy if fresh, else one refresh, which runs onRefresh itself), then the pending alerts of what is in stock now. @return int sent */
    public function runBackInStock(): int
    {
        $all = $this->catalogService?->allProducts() ?? [];
        return $this->backInStock()->onRefresh($all, $all); // old = new: every in-stock SKU/colour counts as ready; sent rows are never resent
    }

    /** SMS-BIS-1: --dry-run: who the next refresh would text (masked); reads only. @return list<string> */
    public function dryRunBackInStock(): array
    {
        return $this->backInStock()->dryRunSms($this->catalogService?->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] ?? []);
    }

    private function eventMail(): EventMail
    {
        return $this->eventMail ??= new EventMail($this->mailer, EventMail::claimInDb($this->pdo()), EventMail::releaseInDb($this->pdo()), $this->config->checkoutEnabled || $this->config->paymentsEnabled, $this->clock, $this->logger);
    }

    private function authController(): AuthController
    {
        return $this->authController ??= new AuthController(
            $this->auth(),
            $this->config->isProduction,
            fn (): OtpService => $this->mobileOtpService(),
            fn (): AccountService => $this->accountService(),
            $this->limiter,
            $this->logger,
            $this->google ??= $this->config->googleClientId === null ? null : new GoogleVerifier($this->config->googleClientId, GoogleVerifier::certsFrom($this->config->catalogCacheDir . '/google_certs.json', $this->clock), $this->clock, $this->logger),
            new TermsRepo($this->pdo(), $this->config->policyVersion, $this->clock, $this->config->otpPepper()),
        );
    }

    /** Mobile sign-in needs the gateway and the pepper; without them the two routes answer 503 before the database is reached. */
    private function mobileOtpService(): OtpService
    {
        if ($this->sms === null || $this->config->otpPepper() === null) {
            throw ApiException::unavailable("We can't send codes right now");
        }
        return $this->otpService();
    }

    /** The code routes of the signed-in customer and the password reset need the pepper; each channel also needs its sender (checked when a code is sent). */
    private function privacyService(): PrivacyService
    {
        if ($this->config->otpPepper() === null) {
            throw ApiException::unavailable('Codes are not set up yet. Please try again later.');
        }
        // FIX2: SMS codes only with a gateway and SMS_ENABLED=true (the same rule as the mobile routes)
        return new PrivacyService($this->pdo(), $this->otpService(), $this->eventMail(), $this->logger, $this->config->smsEnabled && $this->sms !== null);
    }

    private function accountService(): AccountService
    {
        if ($this->config->otpPepper() === null) {
            throw ApiException::unavailable('Codes are not set up yet. Please try again later.');
        }
        if ($this->accountService === null) {
            $this->accountService = new AccountService(
                new CustomerRepo($this->pdo()),
                new SessionRepo($this->pdo()),
                new TokenRepo($this->pdo()),
                $this->otpService(),
                $this->clock,
                $this->logger,
                $this->config->smsEnabled,
                $this->eventMail(),
            );
            $this->accountService->onPasswordChanged = fn (int $id) => $this->passwordChangedSms($id, (int) $this->clock->now()); // SMS-WIRE-2
        }
        return $this->accountService;
    }

    private function otpService(): OtpService
    {
        return $this->otpService ??= new OtpService(
            $this->pdo(),
            new OtpRepo($this->pdo()),
            new CustomerRepo($this->pdo()),
            $this->auth(),
            $this->sms,
            $this->limiter,
            (string) $this->config->otpPepper(),
            $this->clock,
            $this->logger,
            $this->mailer,
        );
    }

    /** FIX2: OpenStreetMap lookups (tests pass a fake fetch). */
    public function geocoder(?\Closure $fetch = null): Geocoder
    {
        return $this->geocoder ??= new Geocoder($this->config->catalogCacheDir . '/geo', $this->clock, $this->config->otpPepper(), $this->logger, $fetch);
    }

    /** FIX2: the address form asks ?fill=1: a pincode answer with no city/state gets them from OpenStreetMap. @param array<string,mixed> $a */
    private function pincodeFill(Request $q, array $a): array
    {
        if (($a['zone'] ?? null) !== null) { // v54: the numbers bag-page.js / pincode.js need for Zones::chargePaise (same rule)
            $rt = $this->shippingRates()->get();
            [$first, $extra] = $rt['zones'][$a['zone']] ?? [$rt['fallbackPaise'], 0];
            $a += ['firstPaise' => $first, 'extraPaise' => $extra, 'freeAbovePaise' => $rt['freeAbovePaise']];
        }
        if (($q->query['fill'] ?? '') === '1' && $a['status'] !== 'invalid' && ($a['city'] === null || $a['state'] === null)) {
            $g = $this->geocoder()->pincode((string) $a['pincode']);
            if ($g !== null) {
                $a['city'] ??= $g['city'];
                $a['state'] ??= $g['state'];
                $a['attribution'] = Geocoder::ATTRIBUTION;
            }
        }
        return $a;
    }

    private function geoReverse(Request $q): Response
    {
        $b = $q->jsonBody();
        $lat = $b['lat'] ?? null;
        $lon = $b['lon'] ?? null;
        if (!is_int($lat) && !is_float($lat) || !is_int($lon) && !is_float($lon)) {
            throw new ApiException(422, 'Your location could not be read. Please type your address.');
        }
        $r = $this->geocoder()->reverse((float) $lat, (float) $lon);
        if ($r === null) {
            throw new ApiException(503, 'We could not find an address for your location. Please type it.');
        }
        return Response::json($r + ['attribution' => Geocoder::ATTRIBUTION])->setHeader('Cache-Control', 'no-store');
    }

    /** FIX2: the configured mailer, for CLI jobs (tools/check_errors.php). */
    public function mailer(): Mailer
    {
        return $this->mailer;
    }

    public function addressRepo(): AddressRepo
    {
        return $this->addressRepo ??= new AddressRepo($this->pdo());
    }

    public function paymentService(): PaymentService // SF4: public for tools/recover_payments.php
    {
        if ($this->razorpay === null || $this->config->razorpayKeyId === null || $this->config->razorpayKeySecret() === null) {
            throw new ApiException(503, 'Online payment is not open yet. Please try again later.', null, null, 'payments-disabled');
        }
        if ($this->paymentService !== null) {
            return $this->paymentService;
        }
        $this->paymentService = new PaymentService(
            new OrderRepo($this->pdo(), $this->clock),
            $this->erp,
            $this->razorpay,
            $this->addressRepo(),
            $this->config->razorpayKeyId,
            (string) $this->config->razorpayKeySecret(),
            $this->clock,
            $this->logger,
            null,
            function (StoredOrder $o): void {
                $this->confirmationMail($o);
                $this->orderSms($o, 'PF_ORDER_PLACED', 'sms_order_placed:' . $o->orderNo); // SF3: once per order
                if ($o->status !== StoredOrder::PAID_PLACING) { // P8: the hook also runs before the ERP leg; the courier waits for the ERP
                    $this->shipments()?->create($o->id);
                } // p12 B6: create the Shiprocket order once the paid order is placed (claim-guarded; not set = queued for tools/shipments_job.php)
            },
            fn (StoredOrder $o, string $paymentId) => $this->orderSms($o, 'PF_PAY_FAILED', 'sms_pay_failed:' . $paymentId), // SF3: once per failed attempt
            fn (StoredOrder $o, string $reason) => $this->refundMails($o, $reason), // SF4b: no SMS (no DLT refund template)
            fn (StoredOrder $o, string $kind) => $this->eventMail()->order('staffErpCancel', ShopInfo::email(), ['orderNo' => $o->orderNo, 'kind' => $kind]), // p28
        );
        $this->paymentService->onAutoRefunded = fn (StoredOrder $o, string $ref) => $this->autoRefundMessages($o, $ref); // GOLIVE2
        $this->paymentService->onRefundProcessed = fn (StoredOrder $o, int $refundPaise, string $outcome) => $this->cancelRefundSms($o, $refundPaise, $outcome); // SMS-WIRE-1b
        $this->paymentService->shippingFor = fn (int $goods, int $qty, string $pin): int => $this->shippingCharge($pin, $qty, $goods); // v54: by zone
        $this->paymentService->pinBlocked = fn (string $pin): bool => $this->pincodeCheck()->check($pin, \Pratyangi\Shipping\Zones::parcel($this->shippingRates()->get(), 1)["weight"])['status'] === 'no'; // p12 B7
        if ($this->config->couponsEnabled) {
            $this->paymentService->coupons = new \Pratyangi\Coupons\Coupons($this->erp instanceof \Pratyangi\Erp\ErpClient ? $this->erp : null); // SF34, B2: ERP-backed
        }
        return $this->paymentService;
    }

    /** SF4b: alert to the shop (SHOP_SUPPORT_EMAIL, info@) and, unless it is only an amount review, the honest "we will refund" to the customer. */
    private function refundMails(StoredOrder $o, string $reason): void
    {
        $this->eventMail()->order('staffAlert', ShopInfo::email(), ['orderNo' => $o->orderNo, 'reason' => $reason, 'paymentId' => (string) $o->paymentRef,
            'paidPaise' => $o->paidAmountPaise ?? 0, 'totalPaise' => $o->totalPaise]);
        if ($reason === 'amount-mismatch') {
            return;
        }
        $customer = (new CustomerRepo($this->pdo()))->findById($o->customerId);
        $email = (string) (($customer['email'] ?? '') ?: ($o->receiptEmail ?? ''));
        $this->eventMail()->order('refundPending', $email, ['orderNo' => $o->orderNo, 'name' => $o->shipTo['name'] !== '' ? $o->shipTo['name'] : (string) ($customer['name'] ?? ''),
            'items' => array_map(static fn (array $i): array => [$i['name'], $i['quantity'], $i['unitPricePaise']], $o->items),
            'itemsTotalPaise' => $o->itemsTotalPaise, 'taxPaise' => $o->taxPaise, 'totalPaise' => $o->totalPaise, 'address' => $o->shipTo['name'] . ', ' . $o->addressText()]);
    }

    /**
     * GOLIVE2: a lost-race order was refunded automatically: the customer gets the email ("Sorry, this saree just sold. Full refund started,
     * 5-7 days.") and the DLT-approved PF_REFUND SMS (a new SMS text needs DLT approval first), the shop a note. Each once per order.
     */
    private function autoRefundMessages(StoredOrder $o, string $refundRef): void
    {
        $paid = $o->paidAmountPaise ?? $o->totalPaise;
        $customer = (new CustomerRepo($this->pdo()))->findById($o->customerId);
        $email = (string) (($customer['email'] ?? '') ?: ($o->receiptEmail ?? ''));
        $this->eventMail()->order('refundStarted', $email, ['orderNo' => $o->orderNo, 'name' => $o->shipTo['name'] !== '' ? $o->shipTo['name'] : (string) ($customer['name'] ?? ''),
            'refundPaise' => $paid, 'items' => array_map(static fn (array $i): array => [$i['name'], $i['quantity'], $i['unitPricePaise']], $o->items),
            'itemsTotalPaise' => $o->itemsTotalPaise, 'taxPaise' => $o->taxPaise, 'totalPaise' => $o->totalPaise, 'address' => $o->shipTo['name'] . ', ' . $o->addressText()]);
        $this->orderSms($o, 'PF_REFUND', 'sms_refund_oos:' . $o->orderNo);
        $this->eventMail()->order('staffAutoRefund', ShopInfo::email(), ['orderNo' => $o->orderNo, 'paymentId' => (string) $o->paymentRef, 'refundPaise' => $paid, 'refundRef' => $refundRef]);
    }

    /** p12: the Shiprocket client, or null while its login or the pickup pincode is not set. */
    /** COD-1: tests set a fake courier here (pincode and COD checks through the App); null = the real one from the config */
    public ?ShippingClient $courierForTests = null;

    private function shiprocket(int $timeout = 10): ?ShippingClient
    {
        if ($this->courierForTests !== null) {
            return $this->courierForTests;
        }
        $login = $this->config->shiprocketLogin();
        return $login === null || $this->config->shiprocketPickupPin === '' ? null
            : new ShiprocketHttpClient($login[0], $login[1], $this->config->shiprocketPickupPin, $this->config->catalogCacheDir . '/shiprocket_token.json', fn (): int => (int) $this->clock->now(), $timeout, logger: $this->logger);
    }

    /** v54: the ERP's zone rates (60 s cache; ERP down = last copy, never fetched = Zones::DEFAULT_RATES). */
    public function shippingRates(): \Pratyangi\Shipping\Rates
    {
        return $this->rates ??= new \Pratyangi\Shipping\Rates($this->erp instanceof \Pratyangi\Erp\ErpClient ? fn (): array => $this->erp->shippingRates() : null,
            $this->config->catalogCacheDir . '/shipping_rates.json', fn (): int => (int) $this->clock->now(), ['freeAbovePaise' => $this->config->freeShippingMinPaise] + \Pratyangi\Shipping\Zones::DEFAULT_RATES);
    }

    /** v54: the delivery charge for an order: zone of the pincode (Shiprocket, else the map), qty sarees, goods after coupon. Bag, checkout and payment start all use this. */
    public function shippingCharge(string $pincode, int $qty, int $goodsPaise): int
    {
        $rates = $this->shippingRates()->get();
        return \Pratyangi\Shipping\Zones::chargePaise($rates, $this->pincodeCheck()->check($pincode, \Pratyangi\Shipping\Zones::parcel($rates, $qty)['weight'])['zone'] ?? null, $qty, $goodsPaise);
    }

    /** DL1 / p12: the pincode check; Shiprocket not set = "Ships across India". */
    public function pincodeCheck(?ShippingClient $client = null): PincodeCheck
    {
        return new PincodeCheck($client ?? $this->shiprocket(3), $this->config->catalogCacheDir . '/pincode', $this->clock, $this->logger);
    }

    /** DL2 / p12: the Shiprocket orders; null while Shiprocket is not set (paid orders wait; the job creates them once it is). Tests pass a fake client. */
    public function shipments(?ShippingClient $client = null): ?Shipments
    {
        $client ??= $this->shiprocket();
        if ($client === null) {
            return null;
        }
        $sms = $this->config->smsEnabled && $this->sms instanceof HttpSmsGateway ? fn (string $mobile, string $template, array $vars) => $this->sms->send($mobile, $template, $vars) : null;
        return new Shipments($this->pdo(), new OrderRepo($this->pdo(), $this->clock), $client, $this->clock,
            $this->eventMail(), EventMail::claimInDb($this->pdo()), $sms, $this->config->shiprocketPickup, $this->config->webUrl, $this->logger,
            fn (int $sarees): array => \Pratyangi\Shipping\Zones::parcel($this->shippingRates()->get(), $sarees), // v54c: weight + box from the ERP settings
            function (string $sku): ?string { // v54g: HSN from the catalogue (null when the ERP has none)
                try {
                    foreach ($this->catalogService->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] as $p) {
                        if ((string) $p['sku'] === $sku) return $p['hsn'] ?? null;
                    }
                } catch (\Throwable) {
                    // the catalogue cannot be read: ship without HSN rather than fail the shipment
                }
                return null;
            });
    }

    /**
     * SF3: a transactional order SMS (DLT template, no marketing consent needed) to the order's delivery number, only with SMS_ENABLED and the
     * real provider, claimed once by $claim in shop_mail_events. Never fails the caller: a failure is logged.
     */
    private function orderSms(StoredOrder $o, string $template, string $claim, ?array $vars = null): void
    {
        $this->guardedSms((string) $o->shipTo['phone'], $template, $claim, $vars ?? \Pratyangi\Sms\SmsTemplates::orderVars($o->orderNo, $o->paidAmountPaise ?? $o->totalPaise), $o->orderNo);
    }

    /** SMS-WIRE-2: the SMS-FIX guard for any SMS ($ref = the order number or "customer N" in the logs, never a phone). */
    private function guardedSms(string $mobile, string $template, string $claim, array $vars, string $ref): bool // true = sent now or earlier
    {
        if (!$this->config->smsEnabled || !$this->sms instanceof HttpSmsGateway) { // SMS-FIX-2: only the real provider may be recorded as sent; off / log mode = one masked line, nothing recorded
            $this->logger->channel('sms')->info('order sms not sent (SMS off or log mode)', ['template' => $template, 'orderNo' => $ref, 'to' => \Pratyangi\Auth\Mobile::mask($mobile)]);
            return false;
        }
        $try = 0;
        try {
            $pdo = $this->pdo();
            $sent = $pdo->prepare('SELECT 1 FROM shop_mail_events WHERE event_key = ?');
            $sent->execute([$claim]);
            if ($sent->fetchColumn() !== false) {
                return true; // already sent (or being sent by another request right now)
            }
            // SMS-FIX-1: at most 3 tries per order + template; "$claim" itself is only kept after the gateway accepted the text
            $claimDb = EventMail::claimInDb($pdo);
            foreach ([1, 2, 3] as $n) {
                if ($claimDb($claim . '#try' . $n)) {
                    $try = $n;
                    break;
                }
            }
            if ($try === 0 || !$claimDb($claim)) {
                return false; // 3 tries used up (logged on the 3rd failure), or another request holds the send
            }
            try {
                $this->sms->send(\Pratyangi\Sms\SmsTemplates::phone($mobile), $template, $vars);
            } catch (\Throwable $e) {
                $pdo->prepare('DELETE FROM shop_mail_events WHERE event_key = ?')->execute([$claim]); // not sent: the next cron run tries again
                throw $e;
            }
            $this->logger->channel('sms')->info('order sms sent', ['template' => $template, 'orderNo' => $ref, 'try' => $try]);
            return true;
        } catch (\Throwable $e) {
            $this->logger->channel('sms')->warn($try === 3 ? 'order sms gave up after 3 tries' : 'order sms failed', ['template' => $template, 'orderNo' => $ref, 'try' => $try, 'exception' => get_class($e)]);
            return false;
        }
    }

    /**
     * SMS-WIRE-1b: PF_CANCEL_REFUND on Razorpay refund.processed only, when the ERP has the order Cancelled (this webhook cancelled it, or it
     * already was), the refund is the full amount paid, PF_REFUND (out of stock) was not sent, and on or after SMS_STATUS_SINCE.
     * The amount comes from the refund entity. Anything else = no SMS, the reason logged. PF_CANCEL_NOPAY stays unwired (no path backs its text).
     */
    private function cancelRefundSms(StoredOrder $o, int $refundPaise, string $outcome): void
    {
        if ($o->paymentMethod !== 'RAZORPAY') {
            return; // COD-1: nothing was paid online (a COD cancel gets PF_CANCEL_NOPAY from the status sync)
        }
        $paid = $o->paidAmountPaise ?? $o->totalPaise;
        $skip = match (true) {
            $outcome !== 'erp-done' => 'not a cancelled order (ERP: ' . $outcome . ')', // erp-manual = packed/dispatched (a return), refund-noted / ignored = nothing cancelled now
            $refundPaise <= 0 || $refundPaise < $paid => 'partial refund',
            $this->mailEventExists('sms_refund_oos:' . $o->orderNo) => 'PF_REFUND already sent',
            $this->config->smsStatusSince === null || $this->clock->now() < $this->config->smsStatusSince => 'before SMS_STATUS_SINCE or key missing',
            default => null,
        };
        if ($skip !== null) {
            $this->logger->channel('sms')->info('cancel sms skipped', ['orderNo' => $o->orderNo, 'reason' => $skip]);
            return;
        }
        $this->orderSms($o, 'PF_CANCEL_REFUND', 'sms_cancel_refund:' . $o->orderNo, \Pratyangi\Sms\SmsTemplates::orderVars($o->orderNo, $refundPaise));
    }

    /** COD-1: COD orders of the last 30 days the ERP has Cancelled that were never delivered (an RTO comes back as Cancelled too: no cash was taken). */
    private function codCancelledIds(): array
    {
        $st = $this->pdo()->prepare("SELECT id FROM shop_orders WHERE payment_method = 'COD' AND status = ? AND shipment_status = 'cancelled' AND paid_at IS NULL AND created_at >= ? ORDER BY id LIMIT 100");
        $st->execute([StoredOrder::PLACED, Clock::sql($this->clock->now() - 30 * 86400)]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** COD-1: PF_CANCEL_NOPAY ("cancelled. No payment was taken.") once per COD order, through the same guard (Http only, 3 tries); SMS_STATUS_SINCE as for the status SMS. */
    private function codCancelSms(StoredOrder $o): void
    {
        $at = $o->shipmentEvents['cancelled'] ?? $o->createdAt;
        if ($o->paymentMethod !== 'COD' || $o->paidAt !== null || $this->config->smsStatusSince === null || $at < $this->config->smsStatusSince) {
            $this->logger->channel('sms')->info('cancel sms skipped', ['orderNo' => $o->orderNo, 'reason' => $o->paymentMethod !== 'COD' || $o->paidAt !== null ? 'not an unpaid COD order' : 'before SMS_STATUS_SINCE or key missing']);
            return;
        }
        $this->orderSms($o, 'PF_CANCEL_NOPAY', 'sms_cancel_nopay:' . $o->orderNo, ['order' => $o->orderNo]);
    }

    private function mailEventExists(string $key): bool
    {
        $st = $this->pdo()->prepare('SELECT 1 FROM shop_mail_events WHERE event_key = ?');
        $st->execute([$key]);
        return $st->fetchColumn() !== false;
    }

    /** SMS-WIRE-1b: order numbers whose PF_CANCEL_REFUND failed at the provider and has tries left (the webhook is not repeated, so the cron retries). */
    private function cancelSmsRetries(): array
    {
        return $this->pdo()->query("SELECT SUBSTRING(t.event_key, 19, CHAR_LENGTH(t.event_key) - 23) FROM shop_mail_events t
            WHERE t.event_key LIKE 'sms\\_cancel\\_refund:%#try1'
            AND NOT EXISTS (SELECT 1 FROM shop_mail_events s WHERE s.event_key = SUBSTRING(t.event_key, 1, CHAR_LENGTH(t.event_key) - 5))
            AND NOT EXISTS (SELECT 1 FROM shop_mail_events s WHERE s.event_key = CONCAT(SUBSTRING(t.event_key, 1, CHAR_LENGTH(t.event_key) - 5), '#try3')) LIMIT 100")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * SMS-WIRE-2: PF_PWD_CHANGED after a password change (today only the forgot-password reset sets one; sign-up does not come here).
     * A security alert: sent without SMS_STATUS_SINCE, but only to the account's VERIFIED mobile, with the shop phone (SHOP_PHONE, 10 digits).
     * Once per change ($at = the change time, part of the key, so the cron retry sends the same time).
     */
    public function passwordChangedSms(int $customerId, int $at): void
    {
        $c = (new CustomerRepo($this->pdo()))->findById($customerId);
        $shop = \Pratyangi\Sms\SmsTemplates::phone(ShopInfo::phone());
        $skip = match (true) {
            $c === null || ($c['mobile'] ?? '') === '' || ($c['mobile_verified_at'] ?? null) === null => 'no verified mobile',
            strlen($shop) !== 10 => 'SHOP_PHONE is not a 10-digit number',
            default => null,
        };
        if ($skip !== null) {
            $this->logger->channel('sms')->info('password sms skipped', ['customer_id' => $customerId, 'reason' => $skip]);
            return;
        }
        $this->guardedSms((string) $c['mobile'], 'PF_PWD_CHANGED', 'sms_pwd_changed:' . $customerId . ':' . $at,
            ['datetime' => \Pratyangi\Sms\SmsTemplates::datetime($at), 'phone' => $shop], 'customer ' . $customerId);
    }

    /** SMS-WIRE-2: [customerId, changeTime] of password SMS the provider refused that still have tries left (the cron retries them). */
    private function passwordSmsRetries(): array
    {
        $keys = $this->pdo()->query("SELECT t.event_key FROM shop_mail_events t WHERE t.event_key LIKE 'sms\\_pwd\\_changed:%#try1'
            AND NOT EXISTS (SELECT 1 FROM shop_mail_events s WHERE s.event_key = SUBSTRING(t.event_key, 1, CHAR_LENGTH(t.event_key) - 5))
            AND NOT EXISTS (SELECT 1 FROM shop_mail_events s WHERE s.event_key = CONCAT(SUBSTRING(t.event_key, 1, CHAR_LENGTH(t.event_key) - 5), '#try3')) LIMIT 100")->fetchAll(\PDO::FETCH_COLUMN);
        return array_values(array_filter(array_map(static fn (string $k): ?array => preg_match('/^sms_pwd_changed:(\d+):(\d+)#try1$/', $k, $m) === 1 ? [(int) $m[1], (int) $m[2]] : null, $keys)));
    }

    /**
     * SMS-WIRE-2: PF_RETURN_REJECTED for each return the ERP reports REJECTED, once per return (key = return number), with the shop phone.
     * The ERP gives no rejection time, so SMS_STATUS_SINCE is checked against the return's request time (created_at, ERP India time):
     * a return asked for before the cutoff never gets the SMS. Retried by the next cron run while the ERP still says REJECTED.
     * @return list<array{ret:string,would:string,sent:bool}> what was (or, with $dryRun, would be) done; $dryRun sends and writes nothing
     */
    private function returnRejectedSms(StoredOrder $o, bool $dryRun = false): array
    {
        if (!$this->erp instanceof \Pratyangi\Erp\ErpClient) {
            return [];
        }
        $st = \Pratyangi\Orders\ReturnService::fromRepo(new OrderRepo($this->pdo(), $this->clock), $this->erp)->status($o->customerId, $o->orderNo);
        $shop = \Pratyangi\Sms\SmsTemplates::phone(ShopInfo::phone());
        $out = [];
        foreach (is_array($st['returns'] ?? null) ? $st['returns'] : [] as $r) {
            $ret = (string) ($r['return_no'] ?? '');
            if (($r['status'] ?? '') !== 'REJECTED' || $ret === '') {
                continue;
            }
            $asked = is_string($r['created_at'] ?? null) ? (new \DateTimeImmutable($r['created_at'], new \DateTimeZone('Asia/Kolkata')))->getTimestamp() : 0;
            $key = 'sms_return_rejected:' . $ret;
            $sent = $this->mailEventExists($key);
            $skip = match (true) {
                $sent => 'already sent',
                $this->config->smsStatusSince === null => 'SMS_STATUS_SINCE not set',
                $asked < $this->config->smsStatusSince => 'before SMS_STATUS_SINCE',
                strlen($shop) !== 10 => 'SHOP_PHONE is not a 10-digit number',
                $this->mailEventExists($key . '#try3') => '3 tries used',
                !$this->config->smsEnabled || !$this->sms instanceof HttpSmsGateway => 'SMS off or log mode',
                default => null,
            };
            $out[] = ['ret' => $ret, 'would' => $skip === null ? 'PF_RETURN_REJECTED' : 'none (' . $skip . ')', 'sent' => $sent];
            if ($dryRun || $sent) {
                continue;
            }
            if ($skip !== null && $skip !== 'SMS off or log mode') { // off / log mode: guardedSms logs its one masked line
                $this->logger->channel('sms')->info('return sms skipped', ['orderNo' => $o->orderNo, 'reason' => $skip]);
                continue;
            }
            $this->guardedSms((string) $o->shipTo['phone'], 'PF_RETURN_REJECTED', $key, ['ret' => $ret, 'order' => $o->orderNo, 'phone' => $shop], $o->orderNo);
        }
        return $out;
    }

    /** @return list<int> delivered PLACED orders of the last 30 days (where a return can be open), most recent first */
    private function deliveredOrderIds(int $limit = 100): array
    {
        $st = $this->pdo()->prepare("SELECT id FROM shop_orders WHERE status = ? AND shipment_status = 'delivered' AND created_at >= ? ORDER BY id DESC LIMIT " . max(1, min(100, $limit)));
        $st->execute([StoredOrder::PLACED, Clock::sql($this->clock->now() - 30 * 86400)]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** SMS-FIX-1: the ERP status pull + its email/SMS for one order, without a customer session (tools/shipments_job.php). false = order missing or the ERP call failed. */
    public function syncOrderStatus(int $orderId): bool
    {
        $o = (new OrderRepo($this->pdo(), $this->clock))->findById($orderId);
        if ($o === null) {
            return false;
        }
        $this->trackFailed = false;
        $this->trackOrder($o);
        return !$this->trackFailed;
    }

    private bool $trackFailed = false;

    /** SMS-FIX-1 (cron): syncOrderStatus for paid orders of the last 30 days that are not delivered / cancelled / returned, oldest check first, at most $limit.
     *  One failing order never stops the rest. Logs and returns counts only (no customer data). */
    public function syncRecentOrders(int $limit = 100): array
    {
        $pdo = $this->pdo();
        $smsKeys = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM shop_mail_events WHERE event_key LIKE 'sms\\_%' AND event_key NOT LIKE '%#try%'")->fetchColumn();
        if ($this->config->smsStatusSince === null) {
            $this->logger->channel('sms')->warn('SMS_STATUS_SINCE is not set: no shipped / delivered SMS is sent');
        }
        $ids = $this->recentOrderIds($limit);
        $before = $smsKeys();
        $errors = 0;
        foreach ($ids as $id) {
            try {
                if (!$this->syncOrderStatus((int) $id)) {
                    $errors++;
                }
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        foreach ($this->cancelSmsRetries() as $no) { // SMS-WIRE-1b: a cancel SMS the provider refused; sent only when refund = amount paid, so the paid amount is the refund
            try {
                $o = (new OrderRepo($this->pdo(), $this->clock))->findPaidByOrderNo((string) $no);
                if ($o !== null && $o->paymentMethod === 'RAZORPAY') { // COD-1: never for a COD order
                    $this->orderSms($o, 'PF_CANCEL_REFUND', 'sms_cancel_refund:' . $o->orderNo, \Pratyangi\Sms\SmsTemplates::orderVars($o->orderNo, $o->paidAmountPaise ?? $o->totalPaise));
                }
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        foreach ($this->codCancelledIds() as $id) { // COD-1: PF_CANCEL_NOPAY for COD orders the ERP cancelled before delivery (first send and retries; once per order)
            try {
                $o = (new OrderRepo($this->pdo(), $this->clock))->findById($id);
                $o === null || $this->codCancelSms($o);
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        foreach ($this->passwordSmsRetries() as [$cid, $at]) { // SMS-WIRE-2: a password SMS the provider refused
            try {
                $this->passwordChangedSms($cid, $at);
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        foreach ($this->deliveredOrderIds() as $id) { // SMS-WIRE-2: returns the ERP rejected
            try {
                $o = (new OrderRepo($this->pdo(), $this->clock))->findById($id);
                $o === null || $this->returnRejectedSms($o);
            } catch (\Throwable $e) {
                $errors++;
            }
        }
        $counts = ['checked' => count($ids), 'sms_sent' => $smsKeys() - $before, 'errors' => $errors];
        $this->logger->channel('sms')->info('order status sync', $counts);
        return $counts;
    }

    /** @return list<int> the cron's orders: PLACED in the last 30 days, not delivered / cancelled / returned, least recently checked first */
    private function recentOrderIds(int $limit): array
    {
        $st = $this->pdo()->prepare("SELECT id FROM shop_orders WHERE status = ? AND (shipment_status IS NULL OR shipment_status NOT IN ('delivered', 'cancelled', 'rto')) AND created_at >= ?
            ORDER BY last_tracked_at IS NOT NULL, last_tracked_at, id LIMIT " . max(1, min(100, $limit)));
        $st->execute([StoredOrder::PLACED, Clock::sql($this->clock->now() - 30 * 86400)]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** SMS-FIX-2 (tools/shipments_job.php --dry-run): per order, its ERP status and the SMS the cron WOULD send. Reads only: no DB write, no SMS, no email, no phone.
     *  @return list<array{orderNo:string,erp:string,would:string,sent:string}> */
    public function dryRunRecentOrders(int $limit = 100): array
    {
        $pdo = $this->pdo();
        $has = static function (string $key) use ($pdo): bool { $st = $pdo->prepare('SELECT 1 FROM shop_mail_events WHERE event_key = ?'); $st->execute([$key]); return $st->fetchColumn() !== false; };
        $out = [];
        foreach ($this->recentOrderIds($limit) as $id) {
            $o = (new OrderRepo($pdo, $this->clock))->findById($id);
            if ($o === null) {
                continue;
            }
            try {
                $t = $this->erp instanceof \Pratyangi\Erp\ErpClient ? $this->erp->trackOrder($o->orderNo) : [];
            } catch (\Throwable $e) {
                $out[] = ['orderNo' => $o->orderNo, 'erp' => 'ERP error', 'would' => 'none', 'sent' => '-'];
                continue;
            }
            $label = (string) ($t['status_label'] ?? '');
            $ship = self::ERP_STEPS[$label] ?? null;
            $template = ['shipped' => 'PF_SHIPPED', 'delivered' => 'PF_DELIVERED'][$ship] ?? null;
            $at = null;
            foreach (is_array($t['history'] ?? null) ? $t['history'] : [] as $h) {
                if (($h['status'] ?? '') === $label && is_string($h['at'] ?? null) && ($ts = strtotime($h['at'])) !== false) {
                    $at = $ts;
                }
            }
            $key = 'sms_' . $ship . ':' . $o->orderNo;
            $sent = $template !== null && $has($key);
            $would = match (true) {
                $template === null => 'none (no SMS for this step)',
                $sent => 'none (already sent)',
                !$this->config->smsEnabled || !$this->sms instanceof HttpSmsGateway => 'none (SMS off or log mode)',
                $this->config->smsStatusSince === null => 'none (SMS_STATUS_SINCE not set)',
                ($at ?? $o->shipmentEvents[$ship] ?? $o->createdAt) < $this->config->smsStatusSince => 'none (before SMS_STATUS_SINCE)',
                $has($key . '#try3') => 'none (3 tries used)',
                default => $template,
            };
            $out[] = ['orderNo' => $o->orderNo, 'erp' => $label !== '' ? $label : '-', 'would' => $would, 'sent' => $template === null ? '-' : ($sent ? 'yes' : 'no')];
        }
        foreach ($this->passwordSmsRetries() as [$cid, $at]) { // SMS-WIRE-2
            $out[] = ['orderNo' => 'customer ' . $cid, 'erp' => '-', 'would' => $this->config->smsEnabled && $this->sms instanceof HttpSmsGateway ? 'PF_PWD_CHANGED (retry)' : 'none (SMS off or log mode)', 'sent' => 'no'];
        }
        foreach ($this->deliveredOrderIds() as $id) { // SMS-WIRE-2: rejected returns
            $o = (new OrderRepo($pdo, $this->clock))->findById($id);
            try {
                foreach ($o === null ? [] : $this->returnRejectedSms($o, true) as $r) {
                    $out[] = ['orderNo' => $o->orderNo . ' / ' . $r['ret'], 'erp' => 'Return rejected', 'would' => $r['would'], 'sent' => $r['sent'] ? 'yes' : 'no'];
                }
            } catch (\Throwable $e) {
                $out[] = ['orderNo' => (string) $o?->orderNo, 'erp' => 'ERP error (returns)', 'would' => 'none', 'sent' => '-'];
            }
        }
        foreach ($this->cancelSmsRetries() as $no) { // SMS-WIRE-1b: a cancel SMS waiting for its retry
            $out[] = ['orderNo' => (string) $no, 'erp' => 'Cancelled (refunded)', 'would' => $this->config->smsEnabled && $this->sms instanceof HttpSmsGateway ? 'PF_CANCEL_REFUND (retry)' : 'none (SMS off or log mode)', 'sent' => 'no'];
        }
        return $out;
    }

    /** p16: ERP status label -> the storefront's shipment step */
    private const ERP_STEPS = ['Packed' => 'packed', 'Shipped' => 'shipped', 'Out for delivery' => 'out', 'Delivered' => 'delivered', 'Cancelled' => 'cancelled'];

    /** p15 B4: the ERP's status at most once a minute per order; ERP down or unknown = the last known status stays. Shipped / Delivered mail once each (claimed). */
    private function trackOrder(StoredOrder $o): StoredOrder
    {
        $now = $this->clock->now();
        if (!$this->erp instanceof \Pratyangi\Erp\ErpClient || in_array($o->shipmentStatus, ['creating', 'failed', 'review', 'delivered', 'cancelled'], true) || ($o->lastTrackedAt !== null && $now - $o->lastTrackedAt < 60)) {
            return $o;
        }
        try {
            $t = $this->erp->trackOrder($o->orderNo);
            $ship = self::ERP_STEPS[$t['status_label'] ?? ''] ?? $o->shipmentStatus;
            $events = [];
            foreach (is_array($t['history'] ?? null) ? $t['history'] : [] as $h) { // p16: each step's own date
                if (isset(self::ERP_STEPS[$h['status'] ?? '']) && is_string($h['at'] ?? null) && ($ts = strtotime($h['at'])) !== false) {
                    $events[self::ERP_STEPS[$h['status']]] = $ts;
                }
            }
            $awb = is_string($t['awb'] ?? null) && preg_match('/^[A-Za-z0-9-]{4,40}$/', $t['awb']) ? $t['awb'] : null;
            $courier = is_string($t['courier'] ?? null) && $t['courier'] !== '' ? mb_substr($t['courier'], 0, 40) : null;
            $repo = new OrderRepo($this->pdo(), $this->clock);
            $repo->saveTracking($o->id, $ship, $awb, $courier, $now, $events);
            if ($ship === 'delivered' && $o->paymentMethod === 'COD') {
                $repo->markCodPaid($o->id); // COD-1: the courier collected the cash: paid now, the invoice opens
            }
            $fresh = $repo->findById($o->id) ?? $o;
            if (in_array($ship, ['shipped', 'out', 'delivered'], true)) {
                $customer = (new CustomerRepo($this->pdo()))->findById($o->customerId);
                $email = ($o->receiptEmail ?? '') !== '' ? (string) $o->receiptEmail : (string) ($customer['email'] ?? '');
                $this->eventMail()->order($ship === 'out' ? 'outForDelivery' : $ship, $email, ['orderNo' => $o->orderNo, 'name' => $o->shipTo['name'] !== '' ? $o->shipTo['name'] : (string) ($customer['name'] ?? ''),
                    'courier' => (string) $fresh->courier, 'awb' => (string) $fresh->awb, 'trackingUrl' => (string) $fresh->awb !== '' ? 'https://shiprocket.co/tracking/' . rawurlencode((string) $fresh->awb) : \Pratyangi\Views\ShopInfo::siteUrl() . '/account/orders/' . rawurlencode($o->orderNo)]);
                // SMS-FIX-1: no PF_OUT_DELIVERY: its approved text asks the customer to keep cash ready, and every order is prepaid (template kept in SmsTemplates)
                // SMS-FIX-2: no backfill: only a step dated (ERP history; else the order's created date) on or after SMS_STATUS_SINCE; key missing = none
                $changedAt = $fresh->shipmentEvents[$ship] ?? $o->createdAt;
                if ($ship !== 'out' && ($this->config->smsStatusSince === null || $changedAt < $this->config->smsStatusSince)) {
                    $this->logger->channel('sms')->info('status sms skipped (before SMS_STATUS_SINCE or key missing)', ['orderNo' => $o->orderNo, 'step' => $ship]);
                } elseif ($ship !== 'out') {
                    $this->orderSms($fresh, $ship === 'shipped' ? 'PF_SHIPPED' : 'PF_DELIVERED', 'sms_' . $ship . ':' . $o->orderNo, $ship === 'shipped' ? ['order' => $o->orderNo, 'courier' => (string) $fresh->courier, 'awb' => (string) $fresh->awb] : ['order' => $o->orderNo]); // DLT templates already approved
                }
            }
            return $fresh;
        } catch (\Throwable $e) {
            $this->logger->warn('order status from the ERP failed', ['orderNo' => $o->orderNo, 'exception' => get_class($e)]);
            $this->trackFailed = true;
            return $o;
        }
    }

    private function confirmationMail(StoredOrder $o): void
    {
        $customer = (new CustomerRepo($this->pdo()))->findById($o->customerId);
        // SF6: the receipt address typed (or kept prefilled) at checkout wins; else the account email
        $email = ($o->receiptEmail ?? '') !== '' ? (string) $o->receiptEmail : (string) ($customer['email'] ?? '');
        $files = [];
        try { // P4: the invoice number is given once, when the paid order is placed (assign() is once per order)
            if ($o->paymentMethod !== 'COD') { // COD-1: no invoice before the cash is collected (it opens once delivered)
                $inv = \Pratyangi\Orders\Invoice::assign($this->pdo(), $o->id, $this->clock->now());
                $files = [str_replace('/', '-', $inv['no']) . '.pdf' => \Pratyangi\Orders\InvoicePdf::render($o, $inv)];
            }
        } catch (\Throwable $e) {
            $this->logger->warn('invoice failed', ['orderNo' => $o->orderNo, 'exception' => get_class($e)]);
        }
        $this->eventMail()->order('orderConfirmed', $email, [
            'orderNo' => $o->orderNo, 'name' => $o->shipTo['name'] !== '' ? $o->shipTo['name'] : (string) ($customer['name'] ?? ''),
            'items' => array_map(fn (array $i): array => [$i['name'], $i['quantity'], $i['unitPricePaise'], $this->mailPhoto($i['sku'] ?? '', $i['imagePath'] ?? null)], $o->items),
            'itemsTotalPaise' => $o->itemsTotalPaise, 'shippingPaise' => $o->shippingPaise, 'taxPaise' => $o->taxPaise, 'discountPaise' => $o->discountPaise, 'totalPaise' => $o->totalPaise, 'address' => $o->shipTo['name'] . ', ' . $o->addressText(),
            'cod' => $o->paymentMethod === 'COD', 'codFeePaise' => $o->codFeePaise, // COD-1
        ], '', $files);
    }

    /** P4: GET /account/orders/<no>/invoice, owner only, a paid order only (an order paid before v44 is numbered on its first download). */
    private function invoiceDownload(Request $request, string $orderNo): Response
    {
        $token = $request->cookie('pf_session');
        $customer = $token === null ? null : $this->auth()->customerForToken($token);
        $o = $customer === null ? null : (new OrderRepo($this->pdo(), $this->clock))->findForCustomer((int) $customer['id'], $orderNo);
        if ($o === null || $o->paidAt === null) {
            return Response::html('Not found', 404)->setHeader('Cache-Control', 'no-store');
        }
        $inv = \Pratyangi\Orders\Invoice::assign($this->pdo(), $o->id, $this->clock->now());
        return Response::raw(\Pratyangi\Orders\InvoicePdf::render($o, $inv), 'application/pdf')->setHeader('Content-Disposition', 'attachment; filename="' . str_replace('/', '-', $inv['no']) . '.pdf"')->setHeader('Cache-Control', 'private, no-store');
    }

    /** P3: absolute URL of an order line photo for the email, '' when the catalogue has none (no picture rather than a wrong one). */
    private function mailPhoto(string $sku, ?string $stored = null): string
    {
        $u = $this->mailPhotoRaw($sku, $stored);
        return $u === '' || str_ends_with($u, '.svg') ? '' : $u . '&fmt=jpg'; // v54g: emails get a JPEG (Gmail), never the SVG placeholder
    }

    private function mailPhotoRaw(string $sku, ?string $stored): string
    {
        if ($stored !== null && $stored !== '') { // P5: the photo saved on the order line first
            return ShopInfo::siteUrl() . \Pratyangi\Orders\OrderCard::photoSrc([], $sku, 320, $stored);
        }
        try {
            $this->mailPhotos ??= \Pratyangi\Orders\OrderCard::photoMap($this->catalogService?->list(['category' => null, 'q' => null, 'limit' => 2000, 'cursor' => null])['page']['products'] ?? []);
        } catch (\Throwable) {
            $this->mailPhotos = [];
        }
        return isset($this->mailPhotos[$sku]) ? ShopInfo::siteUrl() . \Pratyangi\Orders\OrderCard::photoSrc($this->mailPhotos, $sku, 320) : '';
    }

    private function addressController(): AddressController
    {
        return $this->addressController ??= new AddressController($this->addressRepo(), $this->config->smsEnabled ? new NumberVerification($this->pdo(), $this->mobileOtpService(), $this->clock) : null);
    }

    /** The client's x-request-id (cut to 64 characters) when it is plain printable ASCII, otherwise a new UUID. */
    private static function requestId(Request $request): string
    {
        $given = $request->header('x-request-id');
        if ($given !== null && preg_match('/^[\x20-\x7e]*$/D', $given) === 1) {
            return substr($given, 0, 64);
        }
        return Text::uuid();
    }
}
