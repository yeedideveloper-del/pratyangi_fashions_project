<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

/**
 * Where a product picture is loaded from. The ERP serves its pictures at its own address: picture address = ERP base address + "/" + image_path
 * (image_path as the catalogue gives it, already checked by CatalogMapper::verifiedImagePath). A product without a picture, or no ERP address
 * (mock or off), shows the placeholder.
 */
final class ProductImage
{
    public const PLACEHOLDER = '/assets/figma/model-1.webp'; // SF24/SF25: the default (slot '') Figma model photo; pf_placeholder_img($slot) picks per product

    private static ?string $base = null;

    public static function init(?string $erpBaseUrl): void
    {
        self::$base = $erpBaseUrl === null || $erpBaseUrl === '' ? null : rtrim($erpBaseUrl, '/');
    }

    /** The ERP base address without a trailing slash, or '' when pictures are not loaded from the ERP. */
    public static function base(): string
    {
        return self::$base ?? '';
    }

    /** SF24: true when there is no ERP photo (the Figma model photo stands in). */
    public static function missing(?string $imagePath): bool
    {
        return self::$base === null || $imagePath === null || $imagePath === '';
    }

    public static function url(?string $imagePath, string $slot = ''): string
    {
        return self::missing($imagePath) ? \pf_placeholder_img($slot) : self::$base . '/' . ltrim($imagePath, '/');
    }

    /** PX1: the /img source key of a picture: the ERP image_path, or the placeholder under /assets. */
    public static function key(?string $imagePath, string $slot = ''): string
    {
        return self::missing($imagePath) ? \pf_placeholder_img($slot) : ltrim($imagePath, '/');
    }

    /**
     * PX1: the attributes of a resized product picture: src (640w), srcset over every /img width, sizes, width/height (3:4, so nothing shifts),
     * and the loading hints: $eager = above the fold (eager, high priority), else lazy + async decoding.
     */
    public static function attrs(?string $imagePath, string $sizes, bool $eager = false, ?int $w = null, ?int $h = null, string $slot = ''): string
    {
        $k = rawurlencode(self::key($imagePath, $slot));
        $height = $w !== null && $h !== null ? (int) round(640 * $h / $w) : 853; // SF1: the ERP's measured w/h when known
        $set = implode(', ', array_map(static fn (int $w): string => '/img?src=' . $k . '&amp;w=' . $w . ' ' . $w . 'w', [160, 320, 480, 640, 960, 1280]));
        return 'src="/img?src=' . $k . '&amp;w=640" srcset="' . $set . '" sizes="' . htmlspecialchars($sizes, ENT_QUOTES) . '" width="640" height="' . $height . '"'
            . ($eager ? ' loading="eager" fetchpriority="high"' : ' loading="lazy" decoding="async"') . ' draggable="false"' . (self::missing($imagePath) ? ' data-placeholder="1"' : '');
    }

    /** PX1: one resized picture URL (Quick View, the bag / wishlist scripts' starting point). */
    public static function resized(?string $imagePath, int $w = 640, string $slot = ''): string
    {
        return '/img?src=' . rawurlencode(self::key($imagePath, $slot)) . '&w=' . $w;
    }

    /** "https://erp.example.com" (scheme, host and port) for the page's Content-Security-Policy, or null. */
    public static function origin(): ?string
    {
        if (self::$base === null) {
            return null;
        }
        $p = parse_url(self::$base);
        return is_array($p) && isset($p['scheme'], $p['host']) ? $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : null;
    }
}
