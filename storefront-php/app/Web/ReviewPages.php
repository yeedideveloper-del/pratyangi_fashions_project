<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;
use Pratyangi\Reviews\ReviewRepo;
use Pratyangi\Views\View;

/**
 * SF32 (REVIEWS_ENABLED): /account/reviews and /account/reviews/edit?item=<order item id> with the customer's own data,
 * in the Figma screens already built for the preview (demo/account_page, demo/reviews, demo/review_edit with $live = true).
 */
final class ReviewPages
{
    private const COOKIE = 'pf_session';
    private const STYLES = ['1_e1s2q5g68a2.css', '3wh3hbs4o_ca8.css', 'demo.css'];

    /** @param \Closure(string):(array<string,mixed>|null) $sessionLookup @param \Closure():ReviewRepo $repo */
    /** @param \Closure():array<string,?string> $photos sku => ERP imagePath (SF35: the card shows the product photo; none = placeholder) */
    public function __construct(private \Closure $sessionLookup, private \Closure $repo, private ?Logger $logger = null, private ?\Closure $photos = null)
    {
    }

    public static function owns(string $path): bool
    {
        return $path === '/account/reviews' || $path === '/account/reviews/edit';
    }

    public function handle(Request $request, string $path): Response
    {
        $token = $request->cookie(self::COOKIE);
        $row = null;
        if ($token !== null && $token !== '') {
            try {
                $row = ($this->sessionLookup)($token);
            } catch (\Throwable $e) {
                $this->logger?->warn('review pages: session lookup failed', ['exception' => get_class($e)]);
            }
        }
        if (!is_array($row)) {
            return Response::html('', 302)->setHeader('Location', '/login?next=' . $path)->setHeader('Cache-Control', 'no-store');
        }
        $account = HeaderAccount::fromRow($row);
        $customerId = (int) $row['id'];
        if ($path === '/account/reviews') {
            $mine = ($this->repo)()->forCustomer($customerId);
            $photos = $this->photoMap();
            $inner = View::render('demo/reviews', ['live' => true, 'reviews' => array_map(fn (array $r): array => self::card($r, $photos), $mine['reviewed']), 'pending' => array_map(fn (array $r): array => self::card($r, $photos), $mine['pending'])]);
            $body = View::render('demo/account_page', ['account' => $account, 'live' => true, 'section' => 'reviews', 'title' => 'My Reviews', 'sub' => 'Your Feedback helps us grow and serve you better.', 'inner' => $inner]);
            return $this->page('My Reviews', $body);
        }
        $itemId = (string) ($request->query['item'] ?? '');
        $item = preg_match('/^\d{1,9}$/D', $itemId) === 1 ? ($this->repo)()->item($customerId, (int) $itemId) : null;
        if ($item === null) { // not theirs, not delivered or unknown: back to the list
            return Response::html('', 302)->setHeader('Location', '/account/reviews')->setHeader('Cache-Control', 'no-store');
        }
        $review = self::card($item, $this->photoMap());
        $body = View::render('demo/review_edit', ['account' => $account, 'live' => true, 'review' => $review, 'isNew' => !isset($item['id'])]);
        return $this->page(isset($item['id']) ? 'Edit Your Review' : 'Write Your Review', $body);
    }

    /** A repo row in the shape the Figma views read. @param array<string,mixed> $r @return array<string,mixed> */
    private static function card(array $r, array $photos = []): array
    {
        $date = isset($r['date']) ? date('j M Y', strtotime((string) $r['date']) ?: time()) : 'Delivered';
        return ['id' => $r['id'] ?? 0, 'itemId' => $r['itemId'], 'name' => $r['name'], 'variant' => '', 'image' => ProductImage::resized($photos[(string) $r['sku']] ?? null, 320, (string) $r['sku']),
            'photos' => 0, 'date' => $date, 'status' => $r['status'] ?? null, 'text' => $r['text'] ?? ''] + (isset($r['stars']) ? ['rating' => $r['stars']] : []);
    }

    /** @return array<string,?string> a catalogue failure = placeholders, never a broken page */
    private function photoMap(): array
    {
        try {
            return $this->photos === null ? [] : ($this->photos)();
        } catch (\Throwable $e) {
            $this->logger?->warn('review pages: catalogue unavailable', ['exception' => get_class($e)]);
            return [];
        }
    }

    private function page(string $title, string $body): Response
    {
        return Response::html(View::render('layout', [
            'title' => $title . ' | Pratyangi Fashions',
            'description' => 'Your reviews of the sarees delivered to you.',
            'content' => $body,
            'styles' => self::STYLES,
            'scripts' => ['site.js', 'bag.js', 'demo.js', 'reviews.js'],
            'noindex' => true,
        ]))->setHeader('Cache-Control', 'private, no-store')->appendHeader('Vary', 'Cookie');
    }
}
