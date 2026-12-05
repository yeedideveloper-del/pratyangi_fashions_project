<?php
declare(strict_types=1);

namespace Pratyangi\Catalog;

/**
 * SF1: colour variants from the ERP (catalog_products colours[]). One place for parsing, the default colour and the bag/order line key.
 * A line key is "<sku>@<colourId>" (a plain SKU = a product without colours, the old behaviour).
 */
final class Colours
{
    /** @return list<array{id:int,name:string,hex:?string,available:int,photos:list<array{url:string,w:?int,h:?int}>}> invalid rows are dropped */
    public static function parse(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $c) {
            if (!is_array($c) || !is_int($c['id'] ?? null) || $c['id'] < 1 || !is_string($c['name'] ?? null) || trim($c['name']) === '' || count($out) >= 30) {
                continue;
            }
            $hex = is_string($c['hex'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $c['hex']) === 1 ? strtoupper($c['hex']) : null;
            $photos = [];
            foreach (is_array($c['photos'] ?? null) ? $c['photos'] : [] as $ph) {
                $url = is_array($ph) && is_string($ph['url'] ?? null) ? CatalogMapper::verifiedImagePath($ph['url']) : null;
                if ($url !== null && count($photos) < 12) {
                    $dim = static fn (mixed $v): ?int => is_int($v) && $v > 0 && $v < 20000 ? $v : null;
                    $photo = ['url' => $url, 'w' => $dim($ph['w'] ?? null), 'h' => $dim($ph['h'] ?? null)];
                    ($ph['is_cover'] ?? false) === true ? array_unshift($photos, $photo) : $photos[] = $photo;
                }
            }
            $out[] = ['id' => $c['id'], 'name' => trim($c['name']), 'hex' => $hex, 'available' => is_int($c['available'] ?? null) ? max(0, $c['available']) : 0, 'photos' => $photos];
        }
        return $out;
    }

    /** SF21: a product's colour names for the listing filter: its ERP colours, else its single `color`; none = []. @param array<string,mixed> $p @return list<string> */
    public static function names(array $p): array
    {
        $names = array_map(static fn (array $c): string => (string) $c['name'], $p['colours'] ?? []);
        $names = $names !== [] ? $names : [trim((string) ($p['color'] ?? ''))];
        return array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '' && !str_contains($n, '|'))));
    }

    /** The colour shown first: the requested one if it exists, else the first with stock, else the first. @param list<array<string,mixed>> $colours */
    public static function pick(array $colours, ?int $wanted = null): ?array
    {
        foreach ($colours as $c) {
            if ($c['id'] === $wanted) {
                return $c;
            }
        }
        foreach ($colours as $c) {
            if ($c['available'] > 0) {
                return $c;
            }
        }
        return $colours[0] ?? null;
    }

    public static function key(string $sku, ?int $colourId): string
    {
        return $colourId === null ? $sku : $sku . '@' . $colourId;
    }

    /** "SKU@12" -> ['SKU', 12]; "SKU" -> ['SKU', null]. @return array{0:string,1:?int} */
    public static function split(string $key): array
    {
        return preg_match('/^(.+)@([1-9][0-9]{0,9})$/D', $key, $m) === 1 ? [$m[1], (int) $m[2]] : [$key, null];
    }
}
