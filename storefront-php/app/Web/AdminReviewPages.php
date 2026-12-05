<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Reviews\ReviewRepo;
use Pratyangi\Support\Logger;
use Pratyangi\Views\View;

/**
 * REV-1: /admin/reviews, the moderation queue (only with REVIEWS_ENABLED). Same key as the stock-alerts admin (NOTIFY_ADMIN_KEY): typed once
 * with the admin's name, then an 8-hour HttpOnly cookie "pf_admin" = name + HMAC(name, key). The name is what the audit records (moderated_by).
 * Actions are POST /api/v1/admin/... (the app's Origin CSRF check applies). HTTPS only, except on this machine.
 */
final class AdminReviewPages
{
    public const COOKIE = 'pf_admin';
    private const TTL = 8 * 3600;

    /** @param \Closure(string):string $sign HMAC-SHA256 with NOTIFY_ADMIN_KEY ('' when the key is not set) @param \Closure():ReviewRepo $repo */
    public function __construct(private \Closure $sign, private \Closure $keyOk, private \Closure $repo, private ?Logger $logger = null)
    {
    }

    /** The admin's name from a valid cookie, else null. Cookie: base64url(name|expiry).hmac */
    public function admin(Request $request, float $now): ?string
    {
        $c = (string) $request->cookie(self::COOKIE);
        if (preg_match('/^([A-Za-z0-9_-]{4,200})\.([a-f0-9]{64})$/D', $c, $m) !== 1) {
            return null;
        }
        $mac = ($this->sign)('pf-admin|' . $m[1]);
        if ($mac === '' || !hash_equals($mac, $m[2])) {
            return null;
        }
        [$name, $exp] = array_pad(explode('|', (string) base64_decode(strtr($m[1], '-_', '+/'), true), 2), 2, '0');
        return (int) $exp > $now && $name !== '' ? $name : null;
    }

    public function page(Request $request, float $now): Response
    {
        $name = $this->admin($request, $now);
        $body = View::render('admin/reviews', ['name' => $name, 'rows' => $name === null ? [] : ($this->repo)()->pending()]);
        return Response::html(View::render('layout', ['title' => 'Review moderation | Pratyangi Fashions', 'description' => 'Review moderation.', 'content' => $body,
            'scripts' => ['admin-reviews.js'], 'noindex' => true]))->setHeader('Cache-Control', 'private, no-store');
    }

    /** POST /admin/session {key, name}: the key right = the cookie; wrong = 401 (rate limited by the route bucket). */
    public function login(array $b, float $now, bool $https): Response
    {
        $name = is_string($b['name'] ?? null) ? trim(preg_replace('/[^\p{L}\p{N} .\'-]/u', '', $b['name']) ?? '') : '';
        if (!is_string($b['key'] ?? null) || !($this->keyOk)($b['key'])) {
            $this->logger?->warn('admin login refused');
            throw new ApiException(401, 'Not authorised.');
        }
        if ($name === '' || mb_strlen($name) > 40) {
            throw ApiException::validation(['name' => 'Type your name (it is saved with each approval).']);
        }
        $data = rtrim(strtr(base64_encode($name . '|' . (int) ($now + self::TTL)), '+/', '-_'), '=');
        $this->logger?->info('admin login', ['name' => $name]);
        return Response::json(['ok' => true])->setHeader('Cache-Control', 'no-store')
            ->setCookie(self::COOKIE, $data . '.' . ($this->sign)('pf-admin|' . $data), (int) ($now + self::TTL), $https);
    }

    /** POST /admin/reviews/:id {action: approve|reject, reason?} */
    public function moderate(Request $request, float $now, string $id, array $b): Response
    {
        $name = $this->admin($request, $now) ?? throw new ApiException(401, 'Not authorised.');
        $action = $b['action'] ?? null;
        if (preg_match('/^\d{1,9}$/D', $id) !== 1 || !in_array($action, ['approve', 'reject'], true)) {
            throw ApiException::validation(['action' => 'Approve or reject.']);
        }
        $reason = is_string($b['reason'] ?? null) ? $b['reason'] : '';
        if (!($this->repo)()->moderate((int) $id, $action === 'approve', $name, $reason)) {
            throw new ApiException(409, 'This review was already handled or changed. Reload the page.');
        }
        $this->logger?->info('review moderated', ['id' => (int) $id, 'action' => $action, 'by' => $name]);
        return Response::json(['ok' => true])->setHeader('Cache-Control', 'no-store');
    }
}
