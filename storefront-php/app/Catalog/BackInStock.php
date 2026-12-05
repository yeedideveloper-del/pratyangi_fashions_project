<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

use Pratyangi\Http\ApiException;
use Pratyangi\Mail\EventMail;
use Pratyangi\Support\Logger;
use Pratyangi\Web\CatalogLinks;

/**
 * p11b C4/C5: "Notify me" sign-ups (one row per email + SKU + colour) and the restock email when a catalogue refresh sees
 * a SKU/colour go from 0 to more than 0 pieces. No old copy (first write, cache cleared) = nothing is sent.
 * SMS-BIS-1: mobile sign-ups get PF_BACK_IN_STOCK2 in the same pass (App::guardedSms: real provider only, 3 tries, marked after success).
 */
final class BackInStock
{
    public const MAX_PER_REFRESH = 20;
    /** @param \Closure():\PDO $pdo */
    /** SMS-BIS-1: $sms(alertId, mobile, vars): true = sent by the real provider now (or earlier); false = not sent, the row stays pending */
    public function __construct(private \Closure $pdo, private \Closure $mail, private ?Logger $logger = null, private ?\Closure $sms = null)
    {
    }

    /** @param array<string,mixed>|null $product the catalogue item, null = unknown SKU */
    /** v54g: $email or $mobile (one of them, already validated). */
    public function subscribe(?string $email, ?string $mobile, ?array $product, int $colourId): void
    {
        if ($product === null) {
            throw new ApiException(404, 'This product is not available.', 'sku');
        }
        $avail = self::stock($product)[$colourId] ?? null;
        if ($avail === null) {
            throw new ApiException(422, 'Choose a colour of this product.', 'colourId');
        }
        if ($avail > 0) {
            throw new ApiException(409, 'This is in stock now. You can add it to your bag.', 'colourId');
        }
        // dedupe: same email + SKU + colour = the same row; a sign-up after an email went out re-arms it
        ($this->pdo)()->prepare('INSERT INTO shop_stock_alerts (email, mobile, sku, colour_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE notified_at = NULL')
            ->execute([$email, $mobile, (string) $product['sku'], $colourId]);
        if ($mobile !== null) { // SMS-BIS-1: re-arm also clears the row's old SMS claims, so the next restock texts again
            ($this->pdo)()->prepare("DELETE e FROM shop_mail_events e JOIN shop_stock_alerts a ON e.event_key = CONCAT('sms_bis:', a.id) OR e.event_key LIKE CONCAT('sms_bis:', a.id, '#%') WHERE a.mobile = ? AND a.sku = ? AND a.colour_id = ?")
                ->execute([$mobile, (string) $product['sku'], $colourId]);
        }
    }

    /** SMS-BIS-1 dry run: pending mobile sign-ups whose product/colour is in stock now (masked number). @param list<array<string,mixed>> $products @return list<string> */
    public function dryRunSms(array $products): array
    {
        $in = [];
        foreach ($products as $p) {
            foreach (self::stock($p) as $cid => $n) {
                if ($n > 0) {
                    $in[$p['sku'] . '@' . $cid] = true;
                }
            }
        }
        $out = [];
        foreach (($this->pdo)()->query('SELECT id, mobile, sku, colour_id FROM shop_stock_alerts WHERE notified_at IS NULL AND mobile IS NOT NULL ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (isset($in[$r['sku'] . '@' . (int) $r['colour_id']])) {
                $out[] = 'alert ' . $r['id'] . ' | ' . \Pratyangi\Auth\Mobile::mask((string) $r['mobile']) . ' | ' . $r['sku'] . ' colour ' . $r['colour_id'];
            }
        }
        return $out;
    }

    /** CatalogCache hook. @param list<array<string,mixed>> $old @param list<array<string,mixed>> $new @return int emails sent */
    public function onRefresh(array $old, array $new): int
    {
        $before = [];
        foreach ($old as $p) {
            foreach (self::stock($p) as $cid => $n) {
                $before[$p['sku'] . '@' . $cid] = $n;
            }
        }
        $ready = []; // sku@colour => product: known before (a 0 -> more, or still in stock with alerts left over by the cap) and in stock now
        foreach ($new as $p) {
            foreach (self::stock($p) as $cid => $n) {
                if ($n > 0 && isset($before[$p['sku'] . '@' . $cid])) {
                    $ready[$p['sku'] . '@' . $cid] = [$p, $cid];
                }
            }
        }
        $sent = 0;
        if ($ready === []) {
            return 0;
        }
        $pdo = ($this->pdo)();
        // p12 A1: at most MAX_PER_REFRESH emails per refresh, oldest sign-up first; the rest go on the next refresh.
        // shortcut: reads every pending alert row, fine for a few thousand; add an index-driven query when the table grows past that
        // SMS-BIS-1: mobile rows get PF_BACK_IN_STOCK2; they stay pending while SMS is off / not sent (retried on the next refresh)
        foreach ($pdo->query('SELECT id, email, mobile, sku, colour_id FROM shop_stock_alerts WHERE notified_at IS NULL ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($sent >= self::MAX_PER_REFRESH) {
                break;
            }
            [$p, $cid] = $ready[$row['sku'] . '@' . (int) $row['colour_id']] ?? [null, 0];
            if ($p === null) {
                continue;
            }
            $url = CatalogLinks::productHref((string) $p['sku']) . ($cid > 0 ? '&colour=' . $cid : '');
            if ($row['mobile'] !== null) {
                // {#alp#} max 30: the name is cut to 30; the link is the 30-char short product link (colour inside the code)
                $vars = ['product' => mb_substr(trim((string) $p['name']), 0, 30), 'url' => 'https://pratyangi.com/p/' . CatalogLinks::shortCode((string) $p['sku'], $cid)];
                if ($this->sms === null || !($this->sms)((int) $row['id'], (string) $row['mobile'], $vars)) {
                    continue;
                }
            }
            if ($row['email'] !== null) {
                ($this->mail)()->backInStock((int) $row['id'], (string) $row['email'], (string) $p['name'], self::colourName($p, $cid), $url);
            }
            $pdo->prepare('UPDATE shop_stock_alerts SET notified_at = NOW(3) WHERE id = ?')->execute([(int) $row['id']]);
            $sent++;
        }
        if ($sent > 0) {
            $this->logger?->info('notify.restock_sent', ['count' => $sent]);
        }
        return $sent;
    }

    /** colour id => pieces (0 = the product itself when it has no colours). @param array<string,mixed> $p @return array<int,int> */
    private static function stock(array $p): array
    {
        if (($p['colours'] ?? []) === []) {
            return [0 => (int) ($p['availableQuantity'] ?? 0)];
        }
        $out = [];
        foreach ($p['colours'] as $c) {
            $out[(int) $c['id']] = (int) $c['available'];
        }
        return $out;
    }

    /** v54g: admin list for the ERP (read-only): newest first, max 2000 rows, + pending/notified counts per SKU + colour. @return array{rows:list<array<string,mixed>>,counts:list<array<string,mixed>>} */
    public function adminList(?string $status): array
    {
        $w = $status === 'pending' ? ' WHERE notified_at IS NULL' : ($status === 'notified' ? ' WHERE notified_at IS NOT NULL' : '');
        $pdo = ($this->pdo)();
        // shortcut: last 2000 rows only; add paging when sign-ups pass that
        $rows = $pdo->query('SELECT id, email, mobile, sku, colour_id, created_at, notified_at FROM shop_stock_alerts' . $w . ' ORDER BY id DESC LIMIT 2000')->fetchAll(\PDO::FETCH_ASSOC);
        $counts = $pdo->query('SELECT sku, colour_id, SUM(notified_at IS NULL) pending, SUM(notified_at IS NOT NULL) notified FROM shop_stock_alerts GROUP BY sku, colour_id ORDER BY pending DESC, sku')->fetchAll(\PDO::FETCH_ASSOC);
        return ['rows' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'email' => $r['email'], 'mobile' => $r['mobile'], 'sku' => $r['sku'], 'colourId' => (int) $r['colour_id'], 'status' => $r['notified_at'] === null ? 'pending' : 'notified', 'createdAt' => $r['created_at'], 'notifiedAt' => $r['notified_at']], $rows),
            'counts' => array_map(static fn (array $r): array => ['sku' => $r['sku'], 'colourId' => (int) $r['colour_id'], 'pending' => (int) $r['pending'], 'notified' => (int) $r['notified']], $counts)];
    }

    private static function colourName(array $p, int $cid): string
    {
        foreach ($p['colours'] ?? [] as $c) {
            if ((int) $c['id'] === $cid) {
                return (string) $c['name'];
            }
        }
        return '';
    }
}
