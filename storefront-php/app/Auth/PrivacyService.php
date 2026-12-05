<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\ApiException;
use Pratyangi\Http\Context;
use Pratyangi\Mail\EventMail;
use Pratyangi\Support\Logger;

/**
 * FIX1 (DPDP): the signed-in customer's own data as one JSON file, and deleting the account after a code sent to its email.
 * FIX2: an account with no email gets the code by SMS to its own mobile (same code service); with SMS off it is asked to write to EMAIL_US.
 * Deleting keeps the account row as an empty shell (orders point to it: ON DELETE RESTRICT) and keeps every order, because tax law needs the
 * order records; the name, phone and street address on those orders are replaced. City, state and pincode stay (the place of supply on the GST invoice).
 */
final class PrivacyService
{
    public const PURPOSE = 'account_delete';
    public const EMAIL_US = 'Email grievance@pratyangi.com to delete';
    public const GONE_NAME = 'Deleted customer';
    public const GONE_TEXT = 'Removed on request';

    public function __construct(private \PDO $pdo, private OtpService $otp, private ?EventMail $mail = null, private ?Logger $logger = null, private bool $smsEnabled = false)
    {
    }

    /** Where the delete code goes: ['email', address] or ['mobile', number]; null = no code possible here (write to EMAIL_US). @return array{0:string,1:string}|null */
    public function codeTarget(int $customerId): ?array
    {
        $c = $this->one('SELECT email, mobile, mobile_verified_at FROM shop_customers WHERE id = ?', [$customerId]) ?? [];
        if ((string) ($c['email'] ?? '') !== '') {
            return ['email', (string) $c['email']];
        }
        return $this->smsEnabled && (string) ($c['mobile'] ?? '') !== '' && $c['mobile_verified_at'] !== null ? ['mobile', (string) $c['mobile']] : null;
    }

    /** @return array<string,mixed> profile, addresses, consents (every change), acceptances, orders with their items */
    public function export(int $customerId): array
    {
        $profile = $this->one('SELECT name, email, mobile, contact_email, email_verified_at, mobile_verified_at, picture_url, created_at FROM shop_customers WHERE id = ?', [$customerId]);
        $orders = $this->all('SELECT id, order_no, status, payment_method, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, paid_at, placed_at, created_at FROM shop_orders WHERE customer_id = ? ORDER BY id', [$customerId]);
        $items = $this->pdo->prepare('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY id');
        foreach ($orders as &$o) {
            $items->execute([$o['id']]);
            $o['items'] = array_map(static fn (array $i): array => array_diff_key($i, ['id' => 0, 'order_id' => 0]), $items->fetchAll(\PDO::FETCH_ASSOC));
            unset($o['id']);
        }
        unset($o);
        return [
            'exportedAt' => gmdate('c'),
            'note' => 'Money is in paise (100 paise = 1 rupee). Times are UTC.',
            'profile' => $profile,
            'addresses' => $this->all('SELECT type, label, recipient_name, phone, alternate_phone, house, street, city, state, pincode, is_default, created_at FROM shop_customer_addresses WHERE customer_id = ? ORDER BY id', [$customerId]),
            'consents' => $this->all('SELECT channel, granted, source, created_at FROM shop_consent_log WHERE customer_id = ? ORDER BY id', [$customerId]),
            'acceptances' => $this->all('SELECT doc, version, adult, accepted_at, method FROM shop_terms_acceptance WHERE customer_id = ? ORDER BY id', [$customerId]),
            'orders' => $orders,
        ];
    }

    /**
     * Sends the 6-digit code to the account's own email, or by SMS to its own mobile when it has no email.
     * No email and SMS off: nothing is sent; the answer says to write to EMAIL_US (manual: true).
     * @return array{message:string,resendAfter?:int,expiresIn?:int,channel?:string,manual?:bool}
     */
    public function requestDelete(int $customerId, string $clientIp, Context $context): array
    {
        $to = $this->codeTarget($customerId);
        if ($to === null) {
            return ['message' => self::EMAIL_US, 'manual' => true];
        }
        return $this->otp->issue($to[0], self::PURPOSE, $to[1], $customerId, $clientIp, $context) + ['channel' => $to[0]];
    }

    /** With the right code: empties the account, anonymises its orders, ends every session, then sends one confirmation email. */
    public function confirmDelete(int $customerId, string $code): void
    {
        $to = $this->codeTarget($customerId) ?? throw ApiException::badRequest(self::EMAIL_US);
        $email = $to[0] === 'email' ? $to[1] : '';
        $name = (string) ($this->one('SELECT name FROM shop_customers WHERE id = ?', [$customerId])['name'] ?? '');
        // SF19: say which: no code asked for, or the newest code ran out (consume() calls both "invalid")
        $last = $this->one('SELECT expires_at FROM shop_verification_codes WHERE customer_id = ? AND purpose = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1', [$customerId, self::PURPOSE]);
        if ($last === []) {
            throw ApiException::badRequest('Tap "Email me a code" first, then enter the new code.');
        }
        if ((int) strtotime(substr((string) $last['expires_at'], 0, 19) . ' UTC') <= (int) $this->otp->now()) {
            throw ApiException::badRequest('This code has expired. Tap "Resend code" for a new one.');
        }
        $this->otp->consume($to[0], self::PURPOSE, $to[1], $code, $customerId, function () use ($customerId): void {
            $run = fn (string $sql, array $args) => $this->pdo->prepare($sql)->execute($args);
            foreach (['shop_customer_addresses', 'shop_sessions', 'shop_customer_identities', 'shop_consent_log', 'shop_verified_numbers', 'shop_password_resets', 'shop_email_verifications'] as $table) {
                $run("DELETE FROM `{$table}` WHERE customer_id = ?", [$customerId]); // fixed table names, never input
            }
            // SF32: the customer's reviews go too (only once sql/014_reviews.sql has run)
            if ((int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_reviews'")->fetchColumn() > 0) {
                $run('DELETE FROM shop_reviews WHERE customer_id = ?', [$customerId]);
            }
            $run('DELETE FROM shop_verification_codes WHERE customer_id = ? AND purpose <> ?', [$customerId, self::PURPOSE]); // the used delete code is ended by consume()
            $run('UPDATE shop_orders SET ship_name = ?, ship_phone = ?, ship_house = ?, ship_street = ? WHERE customer_id = ?', [self::GONE_NAME, '0000000000', self::GONE_TEXT, self::GONE_TEXT, $customerId]);
            $run('UPDATE shop_customers SET name = ?, email = NULL, mobile = NULL, contact_email = NULL, password_hash = NULL, picture_url = NULL, email_verified_at = NULL, mobile_verified_at = NULL WHERE id = ?', [self::GONE_NAME, $customerId]);
        });
        try {
            \Pratyangi\Views\ShopInfo::photos()?->remove($customerId);
        } catch (\Throwable $e) {
            $this->logger?->exception('account delete: photo not removed', $e, 'warn');
        }
        $this->logger?->channel('auth')->info('account deleted', ['customer_id' => $customerId, 'outcome' => 'success']);
        if ($email !== '') {
            $this->mail?->accountDeleted($customerId, $email, $name); // a mobile-only account has no email to confirm to
        }
    }

    /** @param list<mixed> $args @return array<string,mixed> */
    private function one(string $sql, array $args): array
    {
        return $this->all($sql, $args)[0] ?? [];
    }

    /** @param list<mixed> $args @return list<array<string,mixed>> */
    private function all(string $sql, array $args): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
