<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Address\AddressRepo;
use Pratyangi\Catalog\CatalogService;
use Pratyangi\Demo\DemoData;
use Pratyangi\Orders\OrderCard;
use Pratyangi\Orders\ReceiptCode;
use Pratyangi\Orders\ReturnService;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;
use Pratyangi\Views\View;

/**
 * GET /bag, GET /checkout and GET /account (the pages of the web's app/bag, app/checkout and app/account).
 * The bag lives in the browser, so /bag and /checkout are drawn by public/assets/bag-page.js from the saved bag and the catalogue; the server
 * prints the frame (and, on /bag, the "You May Also Like" cards). /checkout and /account need a session: a signed-out visitor is sent to
 * /login?next=<the page>, as the web does. Every dynamic value is escaped with View::e; nothing from the address is printed.
 */
final class ShopPages
{
    private const COOKIE = 'pf_session';
    private const BAG_STYLES = ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css'];
    private const RECOMMENDED = 4;
    private const MAX_PRODUCTS = 2000;

    /**
     * @param (\Closure(string):(array<string,mixed>|null))|null $sessionLookup cookie token => customer row or null; only called when a pf_session cookie is sent
     * @param (\Closure():AddressRepo)|null $addressRepoFactory
     */
    /** SF32: REVIEWS_ENABLED, the account menu lists My Reviews */
    public bool $reviewsOn = false;
    /** COD-1: fn(Address): ?array{maxPaise,feePaise} when cash on delivery may be offered for that address (App sets it only with COD_ENABLED) */
    public ?\Closure $codOffer = null;
    /** SF34: COUPONS_ENABLED, /checkout/review shows the coupon box */
    public bool $couponsOn = false;
    /** B2 (p9): the live ERP coupons with a code (tap to apply in the coupon box); null = none */
    public ?\Closure $couponList = null;

    public function __construct(
        private CatalogService $catalog,
        private ?\Closure $sessionLookup = null,
        private ?Logger $logger = null,
        private ?\Closure $addressRepoFactory = null,
        private bool $smsEnabled = true,
        private ?\Closure $orderRepoFactory = null, // (\Closure():OrderRepo)
        private bool $demoUi = false, // DEMO_UI: the account menu also lists Membership and My Reviews (preview pages)
        private ?string $receiptKey = null, // UI7b: the secret of the /i?<code> receipt links (null = no receipt links)
        private int $returnDays = 7, // RETURN_WINDOW_DAYS
        private ?\Closure $track = null, // p15 B4: (StoredOrder): StoredOrder, the ERP status (cached 60 s)
        private string $payMode = 'off', // on = PAYMENTS_ENABLED (Razorpay); demo = DEMO_UI preview of a paid order; off = "Online payment opens soon"
        private ?\Closure $returns = null, // EP4f: (): ?ReturnService, null = returns off (no real ERP)
    ) {
    }

    public function bag(Request $request): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        $recommended = $this->recommended();
        $body = View::render('shop/bag', [
            'account' => $row === null ? null : HeaderAccount::fromRow($row),
            'checkoutHref' => $row === null ? '/login?next=/checkout' : '/checkout',
            'recommended' => $recommended,
            'couponsOn' => $this->couponsOn && $row !== null, 'couponPicks' => $this->picks(), // the quote API needs a session
        ]);
        return $this->page($request, 'My Bag | Pratyangi Fashions', 'Review the handwoven sarees in your Pratyangi Fashions bag.', $body, ['site.js', 'bag.js', 'bag-page.js', 'coupon.js', 'pincode.js'], $recommended === null); // v54: pincode.js = the Delivers to line + zone charge
    }

    /** P4: About us (Figma "About us"), public. */
    public function about(Request $request): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        $body = View::render('about', ['account' => $row === null ? null : HeaderAccount::fromRow($row)]);
        return $this->page($request, 'About Us | Pratyangi Fashions', 'About Pratyangi Fashions: who we are, our story, vision, mission and what matters to us.', $body, ['site.js', 'bag.js']);
    }

    public function checkout(Request $request): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        if ($row === null) {
            return $this->signIn($request, '/login?next=/checkout');
        }
        $addresses = [];
        if ($this->addressRepoFactory !== null) {
            try {
                $repo = ($this->addressRepoFactory)();
                if ($repo instanceof AddressRepo) {
                    $addresses = $repo->listForCustomer((int) $row['id']);
                }
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: addresses lookup failed', ['exception' => get_class($e)]);
            }
        }
        $body = View::render('shop/checkout', [
            'account' => HeaderAccount::fromRow($row),
            'addresses' => $addresses,
            'smsEnabled' => $this->smsEnabled,
            'mobile' => (string) ($row['mobile'] ?? ''), // SF19-7: the address form pre-fills it
            'payMode' => $this->payMode,
            'demoUi' => $this->demoUi,
            'couponsOn' => $this->couponsOn, 'couponPicks' => $this->picks(),
        ]);
        $scripts = ['site.js', 'bag.js', 'offers.js', 'address-book.js', 'bag-page.js'];
        $scripts[] = 'coupon.js'; // P7: the box is always shown
        if ($this->payMode === 'on') {
            $scripts[] = 'checkout-continue.js'; // SF36: Continue -> /checkout/review; Razorpay starts there (checkout-pay.js)
        }
        $scripts[] = 'pincode.js'; // DL1: the delivery check by pincode
        return $this->page($request, 'Checkout | Pratyangi Fashions', 'Choose your delivery address and delivery option, then review your Pratyangi Fashions order.', $body, $scripts);
    }

    /**
     * SF35 (Figma 1:14374) /checkout/review?address=<id>: Review & Place Order for the customer's own address (else the default one).
     * The bag is the browser's (bag-page.js); Place Order is the same Razorpay call as /checkout (checkout-pay.js). No address = back to /checkout.
     */
    public function review(Request $request): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        if ($row === null) {
            return $this->signIn($request, '/login?next=/checkout/review');
        }
        $addresses = [];
        if ($this->addressRepoFactory !== null) {
            try {
                $repo = ($this->addressRepoFactory)();
                if ($repo instanceof AddressRepo) {
                    $addresses = $repo->listForCustomer((int) $row['id']);
                }
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: addresses lookup failed', ['exception' => get_class($e)]);
            }
        }
        $want = (string) ($request->query['address'] ?? '');
        $pick = null;
        foreach ($addresses as $a) {
            if ((string) $a->id === $want || ($want === '' && $a->isDefault)) {
                $pick = $a;
            }
        }
        if ($pick === null) {
            return self::perVisitor(Response::html('', 302)->setHeader('Location', '/checkout'), $request->cookie(self::COOKIE), true);
        }
        $cod = null;
        if ($this->payMode === 'on' && $this->codOffer !== null) {
            try {
                $cod = ($this->codOffer)($pick);
            } catch (\Throwable $e) { // COD-1: any doubt = online payment only
                $this->logger?->warn('shop pages: cod check failed', ['exception' => get_class($e)]);
            }
        }
        $body = View::render('shop/checkout_review', ['account' => HeaderAccount::fromRow($row), 'address' => $pick, 'payMode' => $this->payMode === 'on' ? 'on' : 'off', 'cod' => $cod, 'couponsOn' => $this->couponsOn, 'couponPicks' => $this->picks()]);
        $scripts = ['site.js', 'bag.js', 'bag-page.js', 'coupon.js', 'pincode.js']; // v54: the zone charge for the chosen address
        if ($this->payMode === 'on') {
            $scripts[] = 'checkout-pay.js';
        }
        return $this->page($request, 'Review & Place Order | Pratyangi Fashions', 'Review your Pratyangi Fashions order before you pay.', $body, $scripts, true);
    }

    public function account(Request $request, string $section = 'overview'): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        if ($row === null) {
            return $this->signIn($request, '/login?next=/account' . ($section === 'overview' ? '' : '/' . $section));
        }
        // P2 (Figma order dashboard): search by order number or saree name, 10 orders a page
        $orders = $section === 'orders' ? $this->cards((int) ($row['id'] ?? 0)) : [];
        $ordQ = mb_substr(trim((string) ($request->query['q'] ?? '')), 0, 60);
        if ($ordQ !== '') {
            $orders = array_values(array_filter($orders, static fn (array $o): bool => stripos($o['orderNo'], $ordQ) !== false || array_filter($o['items'], static fn (array $i): bool => stripos((string) $i['name'], $ordQ) !== false) !== []));
        }
        $ordPages = max(1, (int) ceil(count($orders) / 10));
        $ordPage = min($ordPages, max(1, (int) ($request->query['page'] ?? 1)));
        $orders = array_slice($orders, ($ordPage - 1) * 10, 10);
        $recent = $section === 'overview' ? array_slice($this->cards((int) ($row['id'] ?? 0)), 0, 3) : [];
        $orderCount = 0;
        if ($this->orderRepoFactory !== null) {
            try {
                $orderCount = ($this->orderRepoFactory)()->countForCustomer((int) $row['id']);
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: orders count failed', ['exception' => get_class($e)]);
            }
        }
        $mobile = '';
        foreach (['mobile', 'phone'] as $key) {
            if (isset($row[$key]) && is_string($row[$key]) && trim($row[$key]) !== '') {
                $mobile = trim($row[$key]);
                break;
            }
        }
        $addresses = [];
        if ($this->addressRepoFactory !== null) {
            try {
                $repo = ($this->addressRepoFactory)();
                if ($repo instanceof AddressRepo) {
                    $addresses = $repo->listForCustomer((int) $row['id']);
                }
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: addresses lookup failed', ['exception' => get_class($e)]);
            }
        }
        $body = View::render('shop/account', [
            'account' => HeaderAccount::fromRow($row),
            'memberSince' => self::memberSince($row['created_at'] ?? null),
            'mobile' => $mobile,
            'mobileVerified' => $mobile !== '' && ($row['mobile_verified_at'] ?? null) !== null, // SF19: a stored number may be unverified (typed at email sign-up)
            'emailVerified' => ($row['email_verified_at'] ?? null) !== null,
            'showVerify' => ($request->query['verify'] ?? '') === '1', // the banner only when asked for: before a first order, a password reset or a change of email
            'addresses' => $addresses,
            'smsEnabled' => $this->smsEnabled,
            'orderCount' => $orderCount,
            'orders' => $orders,
            'recent' => $recent,
            'photos' => $orders !== [] || $recent !== [] ? $this->photos() : [],
            'ordQ' => $ordQ,
            'ordPage' => $ordPage,
            'ordPages' => $ordPages,
            'demoUi' => $this->demoUi,
            'reviewsOn' => $this->reviewsOn,
            'profileView' => ($request->query['view'] ?? '') === 'profile', // phones: /account is the menu, ?view=profile the profile page
            'section' => $section,
        ]);
        return $this->page($request, ($section === 'overview' ? 'My Account' : ucfirst($section)) . ' | Pratyangi Fashions', 'Manage your Pratyangi Fashions orders, addresses and more.', $body, $section === 'overview' ? ['site.js', 'bag.js', 'offers.js', 'address-book.js', 'account.js', 'wishlist.js'] : ['site.js', 'bag.js', 'offers.js', 'address-book.js', 'account.js']); // EP4q: bag.js = window.PratyangiBag for My Orders "Buy Again"
    }

    /**
     * UI7b: GET /account/orders/<orderNo> (detail with timeline; ?placed=1 = the order-placed page) and .../cancel, .../return (reason, confirm).
     * Owner only: another customer's order number is a 404, exactly like one that does not exist.
     */
    public function order(Request $request, string $orderNo, string $action = ''): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        if ($row === null) {
            return $this->signIn($request, '/login?next=' . rawurlencode('/account/orders/' . $orderNo . ($action === '' ? '' : '/' . $action)));
        }
        $card = null;
        foreach ($this->cards((int) ($row['id'] ?? 0), $orderNo) as $c) {
            $card = $c;
        }
        $account = HeaderAccount::fromRow($row);
        if ($card === null) {
            return self::perVisitor(ErrorPages::response(404, $account), $request->cookie(self::COOKIE), true);
        }
        if ($action === '') {
            $placed = ($request->query['placed'] ?? '') === '1';
            $photos = $this->photos(); // SF6/SF8: item photos on the order-placed page and the detail
            $body = View::render('orders/detail', ['account' => $account, 'o' => $card, 'placed' => $placed, 'photos' => $photos,
                'canCancel' => OrderCard::canCancel($card), 'canReturn' => OrderCard::canReturn($card, $this->returnDays, time())]);
            return $this->page($request, 'Order ' . $card['orderNo'] . ' | Pratyangi Fashions', 'Your Pratyangi Fashions order.', $body, ['site.js'], true);
        }
        $returns = $action === 'return' && !$card['demo'] && $this->returns !== null ? ($this->returns)() : null;
        if ($returns !== null) { // EP4f: the real return request (ERP rules); DEMO_UI and "returns off" keep the UI7b WhatsApp page below
            $st = null;
            try {
                $st = $returns->status((int) ($row['id'] ?? 0), $card['orderNo']);
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: return status failed', ['exception' => get_class($e)]);
            }
            $body = View::render('orders/return_request', ['account' => $account, 'o' => $card, 'st' => $st, 'state' => $st === null ? ['help', ''] : ReturnService::state($st)]);
            return $this->page($request, 'Return order ' . $card['orderNo'] . ' | Pratyangi Fashions', 'Your Pratyangi Fashions order.', $body, ['site.js', 'returns.js'], true);
        }
        $allowed = $action === 'cancel' ? OrderCard::canCancel($card) : OrderCard::canReturn($card, $this->returnDays, time());
        $reasons = $action === 'cancel' ? self::CANCEL_REASONS : self::RETURN_REASONS;
        $reason = (string) ($request->query['reason'] ?? '');
        $body = View::render('orders/request', ['account' => $account, 'o' => $card, 'action' => $action, 'allowed' => $allowed, 'reasons' => $reasons,
            'reason' => in_array($reason, $reasons, true) ? $reason : '', 'returnDays' => $this->returnDays]);
        return $this->page($request, ($action === 'cancel' ? 'Cancel order ' : 'Return order ') . $card['orderNo'] . ' | Pratyangi Fashions', 'Your Pratyangi Fashions order.', $body, ['site.js'], true);
    }

    /** UI7b: GET /i?<code> = the payment receipt of one paid order (not a GST invoice). No sign-in: the unguessable code is the key. */
    public function receipt(Request $request): Response
    {
        $code = (string) array_key_first($request->query);
        $card = null;
        if ($this->demoUi && str_starts_with($code, 'demo-')) {
            foreach (DemoData::orders() as $c) {
                $card = $c['orderNo'] === substr($code, 5) ? $c : $card;
            }
        } elseif ($this->receiptKey !== null && $this->orderRepoFactory !== null && ($id = ReceiptCode::check($code, $this->receiptKey)) !== null) {
            try {
                $order = ($this->orderRepoFactory)()->findById($id);
                $card = $order !== null && $order->paidAt !== null ? OrderCard::fromStored($order, $this->receiptKey) : null;
            } catch (\Throwable $e) {
                $this->logger?->warn('shop pages: receipt lookup failed', ['exception' => get_class($e)]);
            }
        }
        if ($card === null) {
            return ErrorPages::response(404)->setHeader('Cache-Control', 'no-store');
        }
        $body = View::render('orders/receipt', ['account' => null, 'o' => $card, 'photos' => $card['demo'] ? [] : $this->photos()]);
        return $this->page($request, 'Payment receipt ' . $card['orderNo'] . ' | Pratyangi Fashions', 'Payment receipt.', $body, ['site.js'], true)
            ->setHeader('X-Robots-Tag', 'noindex'); // Referrer-Policy no-referrer (every page) keeps the code from leaking to a linked site
    }

    private const CANCEL_REASONS = ['Ordered by mistake', 'Found a better price elsewhere', 'Delivery is taking too long', 'Want a different colour or design', 'Other reason'];
    private const RETURN_REASONS = ['Damaged or defective', 'Wrong item received', 'Colour or design differs from the photos', 'Quality not as expected', 'Other reason'];

    /** The customer's orders as OrderCards (DEMO_UI: the mock orders instead), optionally only $orderNo. Never throws. @return list<array<string,mixed>> */
    /** @return array<string,string> order-line SKU -> catalogue picture (OrderCard::photoMap) */
    private function photos(): array
    {
        try {
            return OrderCard::photoMap($this->catalog->list(['category' => null, 'q' => null, 'limit' => self::MAX_PRODUCTS, 'cursor' => null])['page']['products']);
        } catch (\Throwable) {
            return [];
        }
    }

    private function cards(int $customerId, ?string $orderNo = null): array
    {
        if ($this->demoUi) {
            return array_values(array_filter(DemoData::orders(), static fn (array $c): bool => $orderNo === null || $c['orderNo'] === $orderNo));
        }
        if ($this->orderRepoFactory === null) {
            return [];
        }
        try {
            $repo = ($this->orderRepoFactory)();
            $orders = $orderNo === null ? $repo->listForCustomer($customerId) : array_filter([$repo->findForCustomer($customerId, $orderNo)]);
            return $this->withReturns($customerId, array_values(array_map(fn ($o): array => OrderCard::fromStored($this->track === null ? $o : ($this->track)($o), $this->receiptKey), $orders)));
        } catch (\Throwable $e) {
            $this->logger?->warn('shop pages: orders lookup failed', ['exception' => get_class($e)]);
            return [];
        }
    }

    /**
     * EP4f: delivered cards get 'ret' = [request|open|help, label] for My Orders. Inside the shop's own window the ERP decides;
     * outside it (or no delivery date) = help, with no ERP call.
     * shortcut: at most 5 ERP status calls per page (4 s each at worst); a cached return state per order if pages get slow.
     * @param list<array<string,mixed>> $cards @return list<array<string,mixed>>
     */
    private function withReturns(int $customerId, array $cards): array
    {
        $returns = $this->returns !== null ? ($this->returns)() : null;
        $calls = 0;
        foreach ($cards as &$c) {
            if ($returns === null || $c['demo'] || $c['status'] !== 'delivered') {
                continue;
            }
            $c['ret'] = ['help', ''];
            if (OrderCard::canReturn($c, $this->returnDays, time()) && $calls++ < 5) {
                try {
                    $c['ret'] = ReturnService::state($returns->status($customerId, $c['orderNo']));
                } catch (\Throwable $e) {
                    $this->logger?->warn('shop pages: return status failed', ['exception' => get_class($e)]);
                }
            }
        }
        return $cards;
    }

    /** "Oct 2026" from the SQL created_at (UTC), or "" when it is missing or unreadable (the web's memberSince()). */
    private static function memberSince(mixed $createdAt): string
    {
        if (!is_string($createdAt) || $createdAt === '') {
            return '';
        }
        $time = strtotime($createdAt . ' UTC');
        return $time === false ? '' : gmdate('M Y', $time);
    }

    /** The first four in-stock products in the catalogue's order, or null when the catalogue cannot be read (the reason is never shown). @return list<array<string,mixed>>|null */
    private function recommended(): ?array
    {
        try {
            $result = $this->catalog->list(['category' => null, 'q' => null, 'limit' => self::MAX_PRODUCTS, 'cursor' => null]);
        } catch (\Throwable $e) {
            $this->logger?->warn('shop pages: catalogue unavailable', ['exception' => get_class($e)]);
            return null;
        }
        if ($result['page']['nextCursor'] !== null) {
            return null;
        }
        $inStock = array_values(array_filter($result['page']['products'], static fn (array $p): bool => (bool) $p['inStock']));
        return array_slice($inStock, 0, self::RECOMMENDED);
    }

    /** UI8-F: GET /account/photo, the signed-in customer's own photo (the session decides whose; there is no id to guess). None = 404. */
    public function photo(Request $request): Response
    {
        $row = $this->customer($request->cookie(self::COOKIE));
        $file = $row === null ? null : \Pratyangi\Views\ShopInfo::photos()?->path((int) $row['id']);
        if ($file === null || !is_file($file)) {
            return ErrorPages::response(404)->setHeader('Cache-Control', 'no-store');
        }
        return Response::raw((string) file_get_contents($file), 'image/jpeg')->setHeader('Cache-Control', 'private, max-age=86400')->setHeader('X-Content-Type-Options', 'nosniff');
    }

    private function signIn(Request $request, string $to): Response
    {
        $token = $request->cookie(self::COOKIE);
        $response = Response::html('', 302)->setHeader('Location', $to . ($token !== null && $token !== '' ? '&expired=1' : '')); // a cookie that no longer works = the session ended
        return self::perVisitor($response, $request->cookie(self::COOKIE), true);
    }

    /** @param list<string> $scripts file names under /assets */
    private function page(Request $request, string $title, string $description, string $body, array $scripts, bool $noStore = false): Response
    {
        $response = Response::html(View::render('layout', [
            'title' => $title,
            'description' => $description,
            'content' => $body,
            'styles' => self::BAG_STYLES,
            'scripts' => $scripts,
        ]));
        return self::perVisitor($response, $request->cookie(self::COOKIE), $noStore);
    }

    /** The header differs per visitor when a session cookie is sent; a temporary failure or a redirect must not be kept by a cache. */
    private static function perVisitor(Response $response, ?string $token, bool $noStore): Response
    {
        if ($noStore) {
            $response->setHeader('Cache-Control', 'no-store');
        } elseif ($token !== null && $token !== '') {
            $response->setHeader('Cache-Control', 'private, no-store');
        }
        if ($token !== null && $token !== '') {
            $response->appendHeader('Vary', 'Cookie');
        }
        return $response;
    }

    /** The signed-in customer row, or null. Never throws: a page must render whatever happens to the lookup. @return array<string,mixed>|null */
    private function customer(?string $token): ?array
    {
        if ($token === null || $token === '' || $this->sessionLookup === null) {
            return null;
        }
        try {
            $row = ($this->sessionLookup)($token);
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            $this->logger?->warn('shop pages: session lookup failed', ['exception' => get_class($e)]); // class only, never the cookie
            return null;
        }
    }

    /** @return list<string> coupon codes to tap */
    private function picks(): array
    {
        return $this->couponsOn && $this->couponList !== null ? array_values(array_filter(array_map(static fn (array $c): ?string => $c['code'] ?? null, ($this->couponList)()))) : [];
    }
}
