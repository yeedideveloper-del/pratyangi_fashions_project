<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\RateLimiter;
use Pratyangi\Support\Clock;

/** FIX1: shop_terms_acceptance (sql/010): what a new account accepted at sign-up (Terms, Privacy Policy, 18+), with the version and the time. */
final class TermsRepo
{
    public const DOCS = ['terms', 'privacy'];

    public function __construct(private \PDO $pdo, private string $version, private Clock $clock, private ?string $pepper = null)
    {
    }

    /** One row per document, the 18+ confirmation on each; the client address is kept only as a keyed fingerprint (none without a pepper). */
    public function record(int $customerId, string $clientIp, string $method = 'email'): void
    {
        $ipHash = $this->pepper === null ? null : Otp::fingerprint($this->pepper, 'ip', RateLimiter::subnet($clientIp));
        $insert = $this->pdo->prepare('INSERT INTO shop_terms_acceptance (customer_id, doc, version, adult, accepted_at, ip_hash, method) VALUES (?, ?, ?, 1, ?, ?, ?)');
        foreach (self::DOCS as $doc) {
            $insert->execute([$customerId, $doc, $this->version, Clock::sql($this->clock->now()), $ipHash, $method]);
        }
    }

    /** @return list<array{doc:string,version:string,adult:bool,acceptedAt:string}> */
    public function forCustomer(int $customerId): array
    {
        $stmt = $this->pdo->prepare('SELECT doc, version, adult, accepted_at FROM shop_terms_acceptance WHERE customer_id = ? ORDER BY id');
        $stmt->execute([$customerId]);
        return array_map(static fn (array $r): array => ['doc' => (string) $r['doc'], 'version' => (string) $r['version'], 'adult' => (int) $r['adult'] === 1, 'acceptedAt' => (string) $r['accepted_at']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
