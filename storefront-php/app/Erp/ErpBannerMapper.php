<?php
declare(strict_types=1);

namespace Pratyangi\Erp;

use Pratyangi\Support\Text;

/** STORE16: ERP banner rows -> what the home page may show. A row with an unsafe picture path or an unknown link type is left out, never fatal. */
final class ErpBannerMapper
{
    public const MAX = 10;

    /** @param array<mixed> $rows @return list<array{title:string,imageDesktop:string,imageMobile:string,linkType:string,linkValue:string}> */
    public static function mapAll(array $rows): array
    {
        $out = [];
        foreach ($rows as $raw) {
            if (!is_array($raw) || count($out) >= self::MAX) {
                continue;
            }
            $title = is_string($raw['title'] ?? null) ? Text::trim($raw['title']) : '';
            $desk = self::path($raw['image_desktop'] ?? null);
            $mob = self::path($raw['image_mobile'] ?? null);
            $type = $raw['link_type'] ?? null;
            $value = is_string($raw['link_value'] ?? null) ? Text::trim($raw['link_value']) : '';
            if ($title === '' || Text::length($title) > 120 || $desk === null || $mob === null || !in_array($type, ['category', 'product'], true) || $value === '' || Text::length($value) > 80) {
                continue;
            }
            $out[] = ['title' => $title, 'imageDesktop' => $desk, 'imageMobile' => $mob, 'linkType' => $type, 'linkValue' => $value];
        }
        return $out;
    }

    /** Only a picture file directly under uploads/banners/ (the ERP's banner folder). */
    public static function path(mixed $p): ?string
    {
        return is_string($p) && preg_match('/^uploads\/banners\/[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:jpe?g|png|webp)$/Di', $p) === 1 ? $p : null;
    }
}
