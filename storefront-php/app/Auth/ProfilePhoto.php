<?php
declare(strict_types=1);

namespace Pratyangi\Auth;

use Pratyangi\Http\ApiException;

/**
 * UI8-F: the customer's own profile photo. One file per customer, <dir>/<id>.jpg, outside the web root (storage/avatars).
 * Every upload is decoded and drawn again by GD (no EXIF or other metadata survives), at most 512 px a side, saved as JPEG.
 * Served only to its owner (GET /account/photo reads the session's own id). Without GD the feature is off: no pencil, uploads refused.
 */
final class ProfilePhoto
{
    public const MAX_BYTES = 2097152; // SF13B: 2 MB
    public const RULE = 'Choose a JPG, PNG or WebP photo up to 2 MB.';
    private const MAX_SIDE = 512;
    private const MAX_PIXELS = 40000000; // refuses decompression bombs before GD allocates them

    public function __construct(private string $dir)
    {
    }

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    public function path(int $customerId): string
    {
        return $this->dir . '/' . $customerId . '.jpg';
    }

    /** "/account/photo?v=<mtime>" when this customer has a photo, else null. */
    public function url(int $customerId): ?string
    {
        $file = $this->path($customerId);
        return $customerId > 0 && is_file($file) ? '/account/photo?v=' . (int) filemtime($file) : null;
    }

    public function save(int $customerId, string $bytes): void
    {
        if (!self::available()) {
            throw new ApiException(503, 'Photo upload is not available right now.', errorCode: 'PHOTO_UNAVAILABLE');
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ApiException(413, self::RULE, errorCode: 'PHOTO_TOO_BIG');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new ApiException(422, self::RULE, errorCode: 'PHOTO_TYPE');
        }
        $src = @imagecreatefromstring($bytes); // false for WebP when GD has no WebP support
        if ($src === false) {
            throw new ApiException(422, self::RULE, errorCode: 'PHOTO_TYPE');
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h); // SF13B: centre square crop
        $n = max(1, (int) round(min($side, self::MAX_SIDE)));
        $dst = imagecreatetruecolor($n, $n);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // PNG transparency becomes white in the JPEG
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $n, $n, $side, $side);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('profile photo folder cannot be created');
        }
        $tmp = $this->path($customerId) . '.tmp';
        if (!imagejpeg($dst, $tmp, 85) || !rename($tmp, $this->path($customerId))) {
            @unlink($tmp);
            throw new \RuntimeException('profile photo could not be saved');
        }
    }

    public function remove(int $customerId): void
    {
        $file = $this->path($customerId);
        if (is_file($file)) {
            unlink($file);
        }
    }
}
