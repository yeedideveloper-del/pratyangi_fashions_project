<?php
declare(strict_types=1);

namespace Pratyangi\Reviews;

use PDO;
use Pratyangi\Http\ApiException;

/**
 * SF32: product reviews (sql/014_reviews.sql).
 * Rules: only the order's customer, only once its shipment_status is 'delivered', one review per order item.
 * A new or edited review is 'pending'; the product page shows only 'approved' ones (set in the database for now).
 */
final class ReviewRepo
{
    public const MAX_TEXT = 500;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{stars:int,text:string} the cleaned input; ApiException 422 with field errors otherwise */
    public static function validate(mixed $stars, mixed $text): array
    {
        $errors = [];
        if (!is_int($stars) || $stars < 1 || $stars > 5) {
            $errors['stars'] = 'Choose 1 to 5 stars.';
        }
        $text = is_string($text) ? trim(preg_replace('/\s+/u', ' ', $text) ?? '') : '';
        if (mb_strlen($text) > self::MAX_TEXT) {
            $errors['text'] = 'Keep your review under ' . self::MAX_TEXT . ' characters.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return ['stars' => $stars, 'text' => $text];
    }

    /** The order item if this customer may review it (owns the order, delivered), else null. @return array{id:int,sku:string}|null */
    public function eligibleItem(int $customerId, int $orderItemId): ?array
    {
        $st = $this->pdo->prepare("SELECT i.id, i.sku FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id
            WHERE i.id = ? AND o.customer_id = ? AND o.shipment_status = 'delivered'");
        $st->execute([$orderItemId, $customerId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => (int) $row['id'], 'sku' => (string) $row['sku']];
    }

    /** Create or edit the one review of an order item; an edit goes back to 'pending'. Returns the review id. */
    public function save(int $customerId, int $orderItemId, mixed $stars, mixed $text): int
    {
        $clean = self::validate($stars, $text);
        $item = $this->eligibleItem($customerId, $orderItemId);
        if ($item === null) {
            throw ApiException::notFound('You can review a saree once it has been delivered to you.');
        }
        $this->pdo->prepare("INSERT INTO shop_reviews (order_item_id, sku, customer_id, stars, text, status) VALUES (?, ?, ?, ?, ?, 'pending')
            ON DUPLICATE KEY UPDATE stars = VALUES(stars), text = VALUES(text), status = 'pending'")
            ->execute([$item['id'], $item['sku'], $customerId, $clean['stars'], $clean['text']]);
        $st = $this->pdo->prepare('SELECT id FROM shop_reviews WHERE order_item_id = ? AND customer_id = ?');
        $st->execute([$item['id'], $customerId]);
        return (int) $st->fetchColumn();
    }

    /** Only the author's own review; false when there is none. */
    public function delete(int $customerId, int $reviewId): bool
    {
        $st = $this->pdo->prepare('DELETE FROM shop_reviews WHERE id = ? AND customer_id = ?');
        $st->execute([$reviewId, $customerId]);
        return $st->rowCount() === 1;
    }

    /**
     * The account page: written reviews, and delivered items still waiting for one.
     * @return array{reviewed:list<array<string,mixed>>,pending:list<array<string,mixed>>}
     */
    public function forCustomer(int $customerId): array
    {
        $st = $this->pdo->prepare("SELECT i.id AS item_id, i.sku, i.name, r.id, r.stars, r.text, r.status, r.updated_at
            FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id LEFT JOIN shop_reviews r ON r.order_item_id = i.id
            WHERE o.customer_id = ? AND o.shipment_status = 'delivered' ORDER BY o.created_at DESC, i.id");
        $st->execute([$customerId]);
        $out = ['reviewed' => [], 'pending' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $row = ['itemId' => (int) $r['item_id'], 'sku' => (string) $r['sku'], 'name' => (string) $r['name']];
            if ($r['id'] === null) {
                $out['pending'][] = $row;
            } else {
                $out['reviewed'][] = $row + ['id' => (int) $r['id'], 'stars' => (int) $r['stars'], 'text' => (string) $r['text'], 'status' => (string) $r['status'], 'date' => (string) $r['updated_at']];
            }
        }
        return $out;
    }

    /** One of the customer's delivered items with its review if any (the edit page). @return array<string,mixed>|null */
    public function item(int $customerId, int $orderItemId): ?array
    {
        foreach ($this->forCustomer($customerId) as $list) {
            foreach ($list as $row) {
                if ($row['itemId'] === $orderItemId) {
                    return $row;
                }
            }
        }
        return null;
    }

    /**
     * REV-1: the moderation queue, oldest first: product, stars, text, the customer's first name and the order number (no email, no phone).
     * @return list<array{id:int,name:string,sku:string,stars:int,text:string,firstName:string,orderNo:string,date:string}>
     */
    public function pending(int $limit = 200): array
    {
        $st = $this->pdo->query("SELECT r.id, r.sku, r.stars, r.text, r.updated_at, i.name, c.name AS customer, o.order_no FROM shop_reviews r
            JOIN shop_order_items i ON i.id = r.order_item_id JOIN shop_orders o ON o.id = i.order_id JOIN shop_customers c ON c.id = r.customer_id
            WHERE r.status = 'pending' ORDER BY r.updated_at, r.id LIMIT " . max(1, min(500, $limit)));
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'sku' => (string) $r['sku'], 'stars' => (int) $r['stars'], 'text' => (string) $r['text'],
            'firstName' => explode(' ', trim((string) $r['customer']))[0], 'orderNo' => (string) $r['order_no'], 'date' => (string) $r['updated_at']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** REV-1: pending -> approved | rejected, with who and when (and the optional reason). False when it is not pending any more (another admin, or an edit came first). */
    public function moderate(int $id, bool $approve, string $by, string $reason = ''): bool
    {
        $st = $this->pdo->prepare("UPDATE shop_reviews SET status = ?, moderated_by = ?, moderated_at = CURRENT_TIMESTAMP(3), reject_reason = ? WHERE id = ? AND status = 'pending'");
        $st->execute([$approve ? 'approved' : 'rejected', mb_substr($by, 0, 60), $approve || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 200), $id]);
        return $st->rowCount() === 1;
    }

    /** REV-1: the listing cards: sku => [average (1 decimal), count] of approved reviews; a SKU with none is not in the map. @return array<string,array{0:float,1:int}> */
    public function summaryBySku(): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT sku, AVG(stars) a, COUNT(*) n FROM shop_reviews WHERE status = 'approved' GROUP BY sku")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['sku']] = [round((float) $r['a'], 1), (int) $r['n']];
        }
        return $out;
    }

    /** The product page: approved reviews only, newest first, and their count and average. @return array{count:int,average:float,list:list<array{stars:int,text:string,date:string}>} */
    public function approved(string $sku, int $limit = 10): array
    {
        $st = $this->pdo->prepare("SELECT COUNT(*), COALESCE(AVG(stars), 0) FROM shop_reviews WHERE sku = ? AND status = 'approved'");
        $st->execute([$sku]);
        [$count, $avg] = $st->fetch(PDO::FETCH_NUM);
        $list = [];
        if ((int) $count > 0) {
            $st = $this->pdo->prepare("SELECT stars, text, created_at FROM shop_reviews WHERE sku = ? AND status = 'approved' ORDER BY created_at DESC, id DESC LIMIT " . max(1, min(50, $limit)));
            $st->execute([$sku]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $list[] = ['stars' => (int) $r['stars'], 'text' => (string) $r['text'], 'date' => (string) $r['created_at']];
            }
        }
        return ['count' => (int) $count, 'average' => round((float) $avg, 1), 'list' => $list];
    }
}
