<?php
declare(strict_types=1);

namespace Pratyangi\Views;

use Pratyangi\Config;

/**
 * The shop's company details for the footer, the policy pages and the emails. They come from the settings (SHOP_*) and nowhere else;
 * an empty one is not shown. App sets it once per process; a page or mail that runs before that sees the defaults (the brand name only).
 */
final class ShopInfo
{
    /** Looked up in this order under public/assets/images/brand/; the existing emblem is the fallback. */
    private const LOGO_FILES = ['logo_v42.png']; // v42: the CEO logo only
    private const FALLBACK_LOGO = '/assets/images/reference/brand-emblem.webp';

    private static ?Config $config = null;
    private static ?string $brandDir = null;

    /** @param string|null $brandDir the folder of the logo files (tests pass a temporary one) */
    public static function init(Config $config, ?string $brandDir = null): void
    {
        self::$config = $config;
        self::$brandDir = $brandDir;
    }

    /** UI8-F: the profile photo store, or null before init (and in views rendered without a config). */
    public static function photos(): ?\Pratyangi\Auth\ProfilePhoto
    {
        return self::$config === null ? null : new \Pratyangi\Auth\ProfilePhoto(self::$config->photoDir);
    }

    /** The test path of the Google sign-in script, or null (Google's own address is used). */
    public static function googleScriptPath(): ?string
    {
        return self::$config?->googleScriptPath;
    }

    /** POL1: one policy decision (Config::POLICY_KEYS), '' = not decided. */
    public static function policy(string $key): string
    {
        return self::$config?->policy[$key] ?? '';
    }

    public static function returnWindowDays(): int
    {
        return self::$config?->returnWindowDays ?? 7;
    }

    public static function careersEnabled(): bool
    {
        return self::$config?->careersEnabled ?? false;
    }

    /** p26: the try-on works only with the flag on AND an OpenAI key. */
    public static function tryOnReady(): bool
    {
        return (self::$config?->aiTryOnEnabled ?? false) && (self::$config?->openaiKey ?? null) !== null;
    }

    /** AI_TRYON_ENABLED: false = no try-on sections on home (p17); true = the "Coming soon" + "Notify me" sections. */
    public static function aiTryOn(): bool
    {
        return self::$config?->aiTryOnEnabled ?? false;
    }

    /** DEMO_UI: the preview screens and rows are on. */
    public static function demoUi(): bool
    {
        return self::$config?->demoUi ?? false;
    }

    /**
     * SF37: the ONE account menu list (desktop sidebar, phone menu, preview shell, wishlist).
     * @return list<array{0:string,1:string,2:string,3:string,4:string,5:bool}> icon, label, href, key, phone-menu subtitle, Coming soon
     */
    /** P5: the account menu in Figma order (account dashboard PNG); the 6th value true = "Coming soon" (no feature yet, the page says so). Privacy is ours (legal). */
    public static function accountNav(): array
    {
        $reviews = self::$config?->reviewsEnabled ?? false;
        return [['house', 'Overview', '/account', 'overview', 'Profile, Orders &amp; more', false], ['package', 'My Orders', '/account/orders', 'orders', 'Track and view orders', false],
            ['heart', 'Wishlist', '/wishlist', 'wishlist', 'Your favourite items', false], ['map-pin', 'Addresses', '/account/addresses', 'addresses', 'Manage shipping addresses', false],
            ['credit-card', 'Payment Methods', '/account/payments', 'payments', 'Not available yet', true], ['crown', 'Membership', '/account/membership', 'membership', 'Not available yet', true],
            ['star', 'My Reviews', '/account/reviews', 'reviews', $reviews ? 'Product reviews' : 'Not available yet', !$reviews], ['bell', 'Notifications', '/account/notifications', 'notifications', 'Offers and updates', false],
            ['headset', 'Help &amp; Support', '/account/help', 'help', 'Get assistance', false], ['lock-keyhole', 'Privacy', '/account/privacy', 'privacy', 'Download or delete your data', false]];
    }

    /** LIVE1: the pincode box only when a real courier check is on (Shiprocket login set); never a made-up answer. */
    public static function pincodeCheck(): bool
    {
        return self::$config?->shiprocketLogin() !== null;
    }

    /** SF25: the pincodes we deliver to (DELIVERY_PINCODES); [] = not configured yet. @return list<string> */
    public static function deliveryPincodes(): array
    {
        return self::$config?->deliveryPincodes ?? [];
    }

    /** The footer shows the payment-method row only while PAYMENTS_ENABLED=true. */
    public static function paymentsEnabled(): bool
    {
        return self::$config?->paymentsEnabled ?? false;
    }

    private static function brandDir(): string
    {
        return rtrim(self::$brandDir ?? dirname(__DIR__, 2) . '/public/assets/images/brand', '/') . '/';
    }

    /** The registered company name, or the brand name when SHOP_LEGAL_NAME is empty. */
    public static function legalName(): string
    {
        return self::$config?->shopLegalName ?? 'Pratyangi Fashions';
    }

    public static function brandName(): string
    {
        return self::$config?->shopName ?? 'Pratyangi Fashions';
    }

    /** "Pratyangi Fashions (a unit of Vistaraverse E-Cart Private Limited)"; just the brand name when it is the company itself. */
    public static function brandLine(): string
    {
        return self::brandName() === self::legalName() ? self::brandName() : self::brandName() . ' (a unit of ' . self::legalName() . ')';
    }

    public static function seReg(): string
    {
        return self::$config?->shopSeReg ?? '';
    }

    public static function address(): string
    {
        return self::$config?->shopAddress ?? '';
    }

    public static function gstin(): string
    {
        return self::$config?->shopGstin ?? '';
    }

    public static function phone(): string
    {
        return self::$config?->shopPhone ?? '';
    }

    public static function email(): string
    {
        return self::$config?->shopSupportEmail ?? '';
    }

    public static function hours(): string
    {
        return self::$config?->shopHours ?? '';
    }

    /** SF5 data slot from Config::$slots ('' / 0 / false = hidden). */
    public static function slot(string $key): string|int|bool
    {
        return self::$config?->slots[$key] ?? '';
    }

    /** SHOP_SINCE_YEAR, '' = no "since" claim anywhere. */
    public static function sinceYear(): string
    {
        return self::$config?->shopSinceYear ?? '';
    }

    public static function cin(): string
    {
        return self::$config?->shopCin ?? '';
    }

    /** https://wa.me/<digits>, or '' when SHOP_WHATSAPP is empty. */
    public static function whatsappLink(): string
    {
        $digits = self::$config?->shopWhatsapp ?? '';
        return $digits === '' ? '' : 'https://wa.me/' . $digits;
    }

    /** @return array{name:string,email:string,phone:string} the Grievance Officer; every part may be empty */
    public static function grievance(): array
    {
        return ['name' => self::$config?->shopGrievanceName ?? '', 'email' => self::$config?->shopGrievanceEmail ?? '', 'phone' => self::$config?->shopGrievancePhone ?? ''];
    }

    /** FIX1: the Terms / Privacy version a sign-up accepts (POLICY_VERSION) */
    public static function policyVersion(): string
    {
        return self::$config?->policyVersion ?? '1.1';
    }

    /** @return array<string,string> network => https address, only the ones that are set */
    public static function social(): array
    {
        return self::$config?->shopSocial ?? [];
    }

    /**
     * LOGO1: the horizontal lockup (emblem + name + tagline) built by tools/logo_build.php: WebP with a PNG fallback, 1x/2x/3x for the
     * phone (44px tall: the name is then 11px) and desktop (56px) header. width/height are set so nothing shifts. '' when the files are missing
     * (the caller then shows the old emblem + text).
     */
    public static function lockup(bool $priority, bool $gold = false): string
    {
        // EP4i: $gold = the all-gold wordmark (dark footer: maroon text was unreadable there), when its file is present
        if ($gold && is_file(self::brandDir() . 'footer-gold.png')) { // EP4k: owner gold footer, 600px PNG made from footer Framer18.svg (the SVG is 950 KB)
            return '<span class="pf_lockup"><img draggable="false" src="/assets/images/brand/footer-gold.png" width="290" height="61" alt="Pratyangi Fashions" decoding="async" loading="lazy"/></span>';
        }
        // v42: the original logo_v42.png (1160x244, lossless) shown at 290x61 on desktop; CSS sets smaller widths on phones (height follows)
        if (!is_file(self::brandDir() . 'logo_v42.png')) {
            return '';
        }
        return '<span class="pf_lockup"><img draggable="false" src="/assets/images/brand/logo_v42.png" width="290" height="61" alt="Pratyangi Fashions" decoding="async"'
            . ($priority ? ' fetchpriority="high"' : ' loading="lazy"') . '/></span>';
    }

    /** The site-relative address of the logo: a file in public/assets/images/brand/ when there is one, else the existing emblem. */
    public static function logoPath(): string
    {
        foreach (self::LOGO_FILES as $file) {
            if (is_file(self::brandDir() . $file)) {
                return '/assets/images/brand/' . $file;
            }
        }
        return self::FALLBACK_LOGO;
    }

    /** The site's own address (WEB_ORIGIN), no trailing slash: emails need absolute links. */
    public static function siteUrl(): string
    {
        return rtrim(self::$config?->webUrl ?? '', '/');
    }

    /**
     * The email header picture: the navbar logo (emblem, name, tagline) rendered once at 2x as brand/email-logo.png, shown at half its size.
     * Null when the file is not there (the layout then falls back to the emblem and the name as text).
     * @return array{url:string,width:int,height:int}|null
     */
    public static function emailLogo(): ?array
    {
        // EP4k: owner-approved light logo (mail-light.png), shown 290 wide, height by its ratio
        $size = is_file(self::brandDir() . 'mail-light.png') ? getimagesize(self::brandDir() . 'mail-light.png') : false;
        return $size === false ? null : ['url' => self::siteUrl() . '/assets/images/brand/mail-light.png', 'width' => 290, 'height' => (int) round(290 * $size[1] / $size[0])];
    }

    /** The logo of the emails as a full address (an email has no site to be relative to): always brand/logo.png, else the emblem. */
    /** EP4i: the all-gold wordmark for emails (2x file), or null when it is not deployed (then the old logo stays). */
    public static function mailGoldUrl(): ?string
    {
        return is_file(self::brandDir() . 'mail-gold.png') ? self::siteUrl() . '/assets/images/brand/mail-gold.png' : null;
    }

    public static function mailLogoUrl(): string
    {
        $png = is_file(self::brandDir() . 'logo_v42.png') ? '/assets/images/brand/logo_v42.png' : self::FALLBACK_LOGO;
        return self::siteUrl() . $png;
    }

    /** The top-bar messages, one shown at a time. A delivery promise appears only when SHIPPING_FLAT and FREE_SHIPPING_MIN are both above 0. @return list<string> */
    public static function announcements(): array
    {
        $list = self::$config?->shopAnnouncements ?? ['Authentic Handlooms'];
        $free = self::freeShippingText();
        return $free === '' ? $list : array_merge([$free], $list);
    }

    /** v54: the zone rates (App sets it); null in views rendered without an app = Zones::DEFAULT_RATES. @var (\Closure():array)|null */
    public static ?\Closure $rates = null;

    private static function rates(): array
    {
        try {
            return self::$rates !== null ? (self::$rates)() : \Pratyangi\Shipping\Zones::DEFAULT_RATES;
        } catch (\Throwable) {
            return \Pratyangi\Shipping\Zones::DEFAULT_RATES;
        }
    }

    /** p12 B5 / v54: "Free delivery above ₹2,000", or '' when there is no free-delivery amount. */
    public static function freeShippingText(): string
    {
        $min = self::rates()['freeAbovePaise'];
        return $min < 1 ? '' : 'Free delivery above ' . View::rs(intdiv($min, 100));
    }

    /** p12 B10 / v54: the charge rule for the shipping policy, from the zone rates (the lowest first-saree charge). */
    public static function shippingRuleText(): string
    {
        $r = self::rates();
        $from = View::rs(intdiv(min(array_column($r['zones'], 0)), 100));
        $min = $r['freeAbovePaise'];
        return "The delivery charge depends on your pincode's delivery zone and the number of items, from {$from} for one item; the checkout shows it before you pay. "
            . ($min > 0 ? 'Orders of ' . View::rs(intdiv($min, 100)) . ' or more (after any coupon) ship free. ' : '');
    }

    /** p12 B5: the Shipping cell of a price list; bag-page.js / coupon.js fill it from the goods total (same rule as Config::shippingPaise). */
    public static function shippingCell(): string
    {
        $r = self::rates(); // v54: data-flat = the charge until a pincode is known (fallback), data-min = free above; pincode answers bring the zone's first/extra
        return '<dd data-pf="shipping" data-flat="' . $r['fallbackPaise'] . '" data-extra="0" data-min="' . $r['freeAbovePaise'] . '">Free</dd>';
    }

    /** The "tel:" form of the phone number (digits and a leading +), or '' when it has none. */
    public static function phoneLink(): string
    {
        $digits = preg_replace('/[^0-9+]/', '', self::phone()) ?? '';
        return $digits === '' ? '' : 'tel:' . $digits;
    }
}
