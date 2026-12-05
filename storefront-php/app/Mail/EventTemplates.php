<?php
declare(strict_types=1);

namespace Pratyangi\Mail;

use Pratyangi\Views\ShopInfo;

/**
 * The wording of the account and order emails. Each method returns subject + text + html; the look is MailTemplates::layout() (the one layout).
 * Order data is a plain array so the caller decides where it comes from:
 *   orderNo, name, and per email: items [[name, qty, unitPaise]], itemsTotalPaise, taxPaise, totalPaise, address (confirmed);
 *   amountPaise, method, invoiceCode (receipt); courier, awb, trackingUrl (shipped / out for delivery); refundPaise (cancelled, refund); note (return).
 */
final class EventTemplates
{
    /** @return array{subject:string,text:string,html:string} */
    public static function welcome(string $name): array
    {
        $brand = ShopInfo::brandName();
        return self::make("Welcome to {$brand}", 'Welcome', [
            "Thank you for creating your {$brand} account. Handcrafted silk sarees are waiting for you.",
            'You can save addresses, check out faster and see your orders in one place.',
        ], ['label' => 'Start shopping', 'url' => ShopInfo::siteUrl() . '/'], $name);
    }

    /** @return array{subject:string,text:string,html:string} */
    public static function passwordChanged(string $name, string $when): array
    {
        return self::make('Your ' . ShopInfo::brandName() . ' password was changed', 'Password changed', [
            "The password of your account was changed on {$when}.",
            self::notYou(),
        ], null, $name);
    }

    /** FIX1: the account is gone; orders stay for tax records without the name, phone or street address. @return array{subject:string,text:string,html:string} */
    public static function accountDeleted(string $name): array
    {
        return self::make('Your ' . ShopInfo::brandName() . ' account was deleted', 'Account deleted', [
            'Your account, saved addresses, sign-in methods and offer choices have been deleted. You have been signed out everywhere.',
            'We keep your past orders because tax law requires it, with your name, phone number and street address removed.',
            'If you did not ask for this, reply to this email at once.',
        ], null, $name);
    }

    /** To the old address (role "old") and to the new one (role "new"). @return array{subject:string,text:string,html:string} */
    public static function emailChanged(string $name, string $role, string $oldEmail, string $newEmail): array
    {
        $lead = $role === 'old'
            ? "The email address of your account was changed from {$oldEmail} to {$newEmail}. We will no longer write to this address."
            : "{$newEmail} is now the email address of your account (it was {$oldEmail}).";
        return self::make('Your ' . ShopInfo::brandName() . ' email address was changed', 'Email address changed', [$lead, self::notYou()], null, $name);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function orderConfirmed(array $o): array
    {
        $rows = [['Item', 'Qty', 'Price']];
        $imgs = [];
        foreach ($o['items'] as $n => $line) {
            [$item, $qty, $unit] = $line;
            $rows[] = [(string) $item, 'x ' . $qty, self::inr((int) $unit * (int) $qty)];
            if (($line[3] ?? '') !== '') {
                $imgs[$n + 1] = $line[3]; // P3: the item photo (absolute URL)
            }
        }
        return self::order($o, 'is confirmed', 'Order confirmed', [
            'Thank you! We have received your order ' . $o['orderNo'] . ' and are getting it ready.',
            ['rows' => $rows, 'head' => true, 'imgs' => $imgs],
            ['rows' => [['Items', self::inr($o['itemsTotalPaise'])], ['Shipping', ($o['shippingPaise'] ?? 0) > 0 ? self::inr((int) $o['shippingPaise']) : 'Free'], ...((int) ($o['discountPaise'] ?? 0) > 0 ? [['Discount', '-' . self::inr((int) $o['discountPaise'])]] : []), ...((int) ($o['codFeePaise'] ?? 0) > 0 ? [['COD fee', self::inr((int) $o['codFeePaise'])]] : []), ['Tax included', self::inr($o['taxPaise'])], ['Total', self::inr($o['totalPaise'])]], 'strong' => true],
            ...(!empty($o['cod']) ? ['Cash on delivery – pay ' . self::inr((int) $o['totalPaise']) . ' at delivery.'] : []), // COD-1
            'Delivering to: ' . $o['address'],
        ], ['label' => 'View your order', 'url' => ShopInfo::siteUrl() . '/account/orders/' . rawurlencode((string) $o['orderNo'])]);
    }

    /** The link is /i/<code>: the code is random (12+ characters) and made by the caller. @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function paymentReceipt(array $o): array
    {
        return self::order($o, 'payment received', 'Payment received', [
            'We received your payment for order ' . $o['orderNo'] . '.',
            ['rows' => [['Amount paid', self::inr($o['amountPaise'])], ['Payment method', $o['method']]]],
            'This is not a GST tax invoice. The tax invoice is issued at dispatch.',
        ], ['label' => 'View receipt', 'url' => ShopInfo::siteUrl() . '/account/orders'], 'Payment received for your ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function paymentFailed(array $o): array
    {
        return self::order($o, 'payment failed', 'Payment failed', [
            'Your payment for order ' . $o['orderNo'] . ' did not go through. If money was taken from your account, your bank returns it within a few days.',
            'You can try again from your cart.',
        ], ['label' => 'Back to your cart', 'url' => ShopInfo::siteUrl() . '/bag'], 'Payment failed for your ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** DL-prep: the parcel is packed at the warehouse. @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function packed(array $o): array
    {
        return self::order($o, 'is packed', 'Your order is packed', [
            'Order ' . $o['orderNo'] . ' is packed and will be handed to the courier soon.',
        ], ['label' => 'See your order', 'url' => $o['trackingUrl']]);
    }

    /** DL-prep: the courier is bringing the parcel back to the shop (not delivered). @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function returnedToOrigin(array $o): array
    {
        return self::order($o, 'could not be delivered', 'We could not deliver your order', [
            'The courier could not deliver order ' . $o['orderNo'] . ' and is returning it to us.',
            'We will contact you about a new delivery or a refund.',
        ], ['label' => 'See your order', 'url' => $o['trackingUrl']]);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function shipped(array $o): array
    {
        return self::order($o, 'has shipped', 'Your order has shipped', [
            'Good news, order ' . $o['orderNo'] . ' is on its way.',
            ['rows' => [['Courier', $o['courier']], ['AWB number', $o['awb']]]],
        ], ['label' => 'Track your order', 'url' => $o['trackingUrl']]);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function outForDelivery(array $o): array
    {
        return self::order($o, 'is out for delivery', 'Out for delivery', [
            'Order ' . $o['orderNo'] . ' is out for delivery today. Please keep your phone with you.',
            ['rows' => [['Courier', $o['courier']], ['AWB number', $o['awb']]]],
        ], ['label' => 'Track your order', 'url' => $o['trackingUrl']]);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function delivered(array $o): array
    {
        return self::order($o, 'was delivered', 'Delivered', [
            'Order ' . $o['orderNo'] . ' was delivered. We hope you love it.',
            'If anything is not right, write to us and we will help.',
        ], self::orderButton());
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function cancelled(array $o): array
    {
        $p = ['Order ' . $o['orderNo'] . ' was cancelled.'];
        if (($o['refundPaise'] ?? 0) > 0) {
            $p[] = 'Your refund of ' . self::inr((int) $o['refundPaise']) . ' has been started. It reaches your original payment method in 5 to 7 working days.';
        }
        return self::order($o, 'was cancelled', 'Order cancelled', $p, null);
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function refundProcessed(array $o): array
    {
        return self::order($o, 'refund processed', 'Refund processed', [
            'We have refunded ' . self::inr((int) $o['refundPaise']) . ' for order ' . $o['orderNo'] . ' to your original payment method.',
            'Your bank may take 5 to 7 working days to show it.',
        ], null, 'Refund processed for your ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** SF4b: paid, but we cannot send the order (sold out / late payment): an honest "we will refund". @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function refundPending(array $o): array
    {
        return self::order($o, 'we will refund you', 'We will refund your payment', [
            'We received your payment for order ' . $o['orderNo'] . ', but we are sorry: we cannot send this order (an item sold out or the payment arrived after the order had closed).',
            'We will refund the full amount to your original payment method. You do not need to do anything. Your bank may take 5 to 7 working days to show it.',
        ], null, 'We will refund your ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** GOLIVE2: paid, but the saree went to another buyer a moment earlier: the full refund has already been started. @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function refundStarted(array $o): array
    {
        return self::order($o, 'full refund started', 'Sorry, this saree just sold', [
            'Sorry, this saree just sold. Full refund started, 5-7 days.',
            'We have refunded ' . self::inr((int) $o['refundPaise']) . ' for order ' . $o['orderNo'] . ' to your original payment method. You do not need to do anything.',
        ], null, 'Refund started for your ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** GOLIVE2: to the shop: a lost-race order was refunded automatically (nothing to do; the refund id for the books). @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function staffAutoRefund(array $o): array
    {
        $text = 'Order ' . $o['orderNo'] . ': the piece was sold or reserved by another order before this payment reached the ERP. The full amount '
            . self::inr((int) $o['refundPaise']) . ' (payment ' . $o['paymentId'] . ') was refunded automatically, refund ' . $o['refundRef'] . '. No ERP order was made. Nothing to do.';
        return ['subject' => '[INFO] Order ' . $o['orderNo'] . ' refunded automatically (out of stock)', 'text' => $text, 'html' => '<p>' . htmlspecialchars($text, ENT_QUOTES) . '</p>'];
    }

    /** SF4b: to the shop (SHOP_SUPPORT_EMAIL): a paid order needs a person (refund by hand / amount review). @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function staffAlert(array $o): array
    {
        $text = 'ACTION NEEDED: order ' . $o['orderNo'] . ' (' . $o['reason'] . '). Payment ' . $o['paymentId'] . ', paid ' . self::inr((int) $o['paidPaise'])
            . ', order total ' . self::inr((int) $o['totalPaise']) . '. No ERP order was made. Check it in the Razorpay Dashboard and refund by hand if right.';
        return ['subject' => '[ALERT] Order ' . $o['orderNo'] . ' needs ' . ($o['reason'] === 'amount-mismatch' ? 'review' : 'a refund'), 'text' => $text, 'html' => '<p>' . htmlspecialchars($text, ENT_QUOTES) . '</p>'];
    }

    /** p28: to the shop: a refunded order the ERP could not release by itself. kind: packed | unreachable. @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function staffErpCancel(array $o): array
    {
        $text = $o['kind'] === 'packed'
            ? 'Order ' . $o['orderNo'] . ' refunded but ERP order already packed: handle return manually.'
            : 'Order ' . $o['orderNo'] . ' refunded but the ERP could not be reached to release its reserved stock: cancel it in the ERP (Online Orders) by hand.';
        return ['subject' => '[ALERT] Order ' . $o['orderNo'] . ' refunded: ERP needs a person', 'text' => $text, 'html' => '<p>' . htmlspecialchars($text, ENT_QUOTES) . '</p>'];
    }

    /** @param array<string,mixed> $o @return array{subject:string,text:string,html:string} */
    public static function returnUpdate(array $o): array
    {
        return self::order($o, 'return update', 'Return update', [
            'Here is the latest on the return for order ' . $o['orderNo'] . ':',
            $o['note'],
        ], null, 'Update on your return for ' . ShopInfo::brandName() . ' order ' . $o['orderNo']);
    }

    /** 199900 -> "â¹1,999": the shared price format (View::paise). */
    public static function inr(int $paise): string
    {
        return \Pratyangi\Views\View::paise($paise);
    }

    private static function notYou(): string
    {
        return ShopInfo::email() === '' ? 'Not you? Please contact us at once.' : 'Not you? Contact ' . ShopInfo::email() . '.';
    }

    /** @return array{label:string,url:string} */
    private static function orderButton(): array
    {
        return ['label' => 'View your order', 'url' => ShopInfo::siteUrl() . '/account/orders'];
    }

    /** @param array<string,mixed> $o @param list<mixed> $paragraphs @param array{label:string,url:string}|null $button @return array{subject:string,text:string,html:string} */
    private static function order(array $o, string $what, string $title, array $paragraphs, ?array $button, ?string $subject = null): array
    {
        return self::make($subject ?? 'Your ' . ShopInfo::brandName() . ' order ' . $o['orderNo'] . ' ' . $what, $title, $paragraphs, $button, (string) $o['name']);
    }

    /** @param list<mixed> $paragraphs @param array{label:string,url:string}|null $button @return array{subject:string,text:string,html:string} */
    /** p11b C5: the product a customer asked about is back. @return array{subject:string,text:string,html:string} */
    public static function backInStock(string $productName, string $colour, string $url): array
    {
        $what = $colour === '' ? $productName : $productName . ' (' . $colour . ')';
        return self::make('Back in stock: ' . $what, 'Back in stock', [
            "{$what} is available again. You asked us to tell you.",
            'Pieces are limited, so it may sell out again.',
        ], ['label' => 'View product', 'url' => ShopInfo::siteUrl() . $url], null);
    }

    private static function make(string $subject, string $title, array $paragraphs, ?array $button, ?string $name): array
    {
        return ['subject' => $subject] + MailTemplates::layout($title, $paragraphs, $button, $name);
    }
}
