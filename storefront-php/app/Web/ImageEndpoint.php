<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Catalog\ProductImage;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;

/**
 * PX1: GET /img?src=<image>&w=<width> — a product picture resized for the screen, WebP (or JPEG when the browser or GD has no WebP).
 * Not a proxy: src is either a catalogue product's ERP image_path (exact match) or a picture under our own /assets/images/; anything else is 404.
 * The ERP address comes only from the configuration, never from the request, so no user-given URL or host is ever fetched.
 * Results are cached on disk (outside public/), keyed by hash(src + width + format), capped at 500 MB (oldest removed first), built under a lock.
 * When GD is missing or the original cannot be read: 302 to the original picture (logged once per process), never a broken image.
 */
final class ImageEndpoint
{
    public const WIDTHS = [160, 320, 480, 640, 960, 1280];
    private const MAX_CACHE_BYTES = 500 * 1024 * 1024;
    private const MAX_SOURCE_BYTES = 20 * 1024 * 1024;
    public const NO_PHOTO = '/assets/figma/model-1.webp'; // SF24: a gone picture shows a Figma model photo
    private static bool $fallbackLogged = false;

    /**
     * @param \Closure(): list<string> $erpPaths the catalogue's image paths (the only ERP pictures we resize)
     * @param ?\Closure(string): ?string $fetch reads an ERP picture by its full URL (tests pass a fake); null = curl
     */
    public function __construct(
        private string $publicDir,
        private string $cacheDir,
        private \Closure $erpPaths,
        private ?Logger $logger = null,
        private ?bool $gd = null,
        private ?\Closure $fetch = null,
    ) {
        $this->gd ??= extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    /** The allowed width closest to $w (ties go to the larger one). */
    public static function snap(int $w): int
    {
        $best = self::WIDTHS[0];
        foreach (self::WIDTHS as $c) {
            if (abs($c - $w) <= abs($best - $w)) {
                $best = $c;
            }
        }
        return $best;
    }

    public function handle(Request $request): Response
    {
        $src = (string) ($request->query['src'] ?? '');
        $w = self::snap((int) ($request->query['w'] ?? 0));
        $original = $this->originalUrl($src);
        if ($original === null) {
            return Response::raw('Not found', 'text/plain; charset=utf-8', 404);
        }
        if (str_starts_with($src, '/assets/') && str_ends_with($src, '.svg')) { // SF2: the "No photo" placeholder is a vector: nothing to resize
            return Response::raw((string) file_get_contents($this->publicDir . $src), 'image/svg+xml')->setHeader('Cache-Control', 'public, max-age=86400');
        }
        $webp = $this->gd && function_exists('imagewebp') && str_contains((string) $request->header('Accept'), 'image/webp') && ($request->query['fmt'] ?? '') !== 'jpg'; // v54g: &fmt=jpg = always JPEG (emails: Gmail)
        $format = $webp ? 'webp' : 'jpeg';
        $key = hash('sha256', $src . '|' . $w . '|' . $format);
        $etag = '"' . substr($key, 0, 32) . '"';
        $file = $this->cacheDir . '/' . substr($key, 0, 2) . '/' . $key . '.' . ($webp ? 'webp' : 'jpg');
        if (!$this->gd) {
            return $this->fallback($original, 'GD is not available on this server');
        }
        if ((string) $request->header('If-None-Match') === $etag && is_file($file)) {
            return $this->headers(Response::raw('', 'image/' . $format, 304), $etag, $src);
        }
        if (!is_file($file) && ($why = $this->build($src, $original, $w, $webp, $file)) !== null) {
            // SF1b: a picture that is gone shows "No photo" (never a broken icon); one GD cannot decode is sent as it is
            if ($why === 'missing') {
                return Response::raw('', 'text/plain; charset=utf-8', 302)->setHeader('Location', self::NO_PHOTO)->setHeader('Cache-Control', 'no-store');
            }
            $info = strlen($why) > 16 ? @getimagesizefromstring($why) : false;
            $type = is_array($info) ? (string) $info['mime'] : '';
            return in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
                ? $this->headers(Response::raw($why, $type), '"' . substr(hash('sha256', $why), 0, 32) . '"', $src)
                : $this->fallback($original, 'the original picture could not be resized');
        }
        $body = (string) @file_get_contents($file);
        @touch($file); // recently served files are the last to be removed when the cache is full
        return $this->headers(Response::raw($body, 'image/' . $format), $etag, $src);
    }

    /** The original picture's address for an allowed src, else null. */
    private function originalUrl(string $src): ?string
    {
        if ($src === '' || strlen($src) > 300 || str_contains($src, "\0") || str_contains($src, '\\') || preg_match('#(^|/)\.{1,2}(/|$)#', $src) === 1 || preg_match('#^[a-z][a-z0-9+.-]*:#i', $src) === 1 || str_starts_with($src, '//')) {
            return null; // no scheme, no host, no climbing out of a folder
        }
        if (str_starts_with($src, '/assets/images/') || str_starts_with($src, '/assets/figma/')) {
            $root = realpath($this->publicDir . (str_starts_with($src, '/assets/figma/') ? '/assets/figma' : '/assets/images'));
            $real = realpath($this->publicDir . $src);
            return $root !== false && $real !== false && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR) ? $src : null;
        }
        if (ProductImage::base() === '' || !in_array($src, ($this->erpPaths)(), true)) {
            return null;
        }
        return ProductImage::url($src);
    }

    /** null = built; 'missing' = the original could not be read; otherwise the original bytes (it could not be resized). */
    private function build(string $src, string $original, int $w, bool $webp, string $file): ?string
    {
        $bytes = null;
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return 'cache';
        }
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            return 'cache';
        }
        try {
            flock($lock, LOCK_EX); // a second request for the same picture waits here and then finds the finished file
            if (is_file($file)) {
                return null;
            }
            $bytes = str_starts_with($src, '/assets/') ? @file_get_contents($this->publicDir . $src) : $this->fetchErp($original);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
                return 'missing';
            }
            $img = @imagecreatefromstring($bytes);
            if ($img === false) {
                return $bytes;
            }
            $ow = imagesx($img);
            $oh = imagesy($img);
            $tw = min($w, $ow); // never upscale
            $th = max(1, (int) round($oh * $tw / $ow));
            $out = imagecreatetruecolor($tw, $th);
            if ($webp) {
                imagealphablending($out, false);
                imagesavealpha($out, true);
                imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            } else {
                imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // JPEG has no transparency
            }
            imagecopyresampled($out, $img, 0, 0, 0, 0, $tw, $th, $ow, $oh);
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $ok = $webp ? imagewebp($out, $tmp, 78) : imagejpeg($out, $tmp, 80);
            if (!$ok || !@rename($tmp, $file)) {
                @unlink($tmp);
                return $bytes;
            }
            if (random_int(1, 50) === 1) { // shortcut: the size cap is checked on 1 write in 50, fine at shop scale; a cron job if traffic grows
                $this->prune();
            }
            return null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($file . '.lock');
        }
    }

    /** Over 500 MB: remove the least recently served files until under. */
    public function prune(): void
    {
        $files = [];
        $total = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && preg_match('/\.(webp|jpg)$/', $f->getFilename()) === 1) {
                $files[] = [$f->getMTime(), $f->getSize(), $f->getPathname()];
                $total += $f->getSize();
            }
        }
        sort($files);
        foreach ($files as [, $size, $path]) {
            if ($total <= self::MAX_CACHE_BYTES) {
                break;
            }
            if (@unlink($path)) {
                $total -= $size;
            }
        }
    }

    private function fetchErp(string $url): ?string
    {
        if ($this->fetch !== null) {
            return ($this->fetch)($url);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => self::MAX_SOURCE_BYTES]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return is_string($body) && $status === 200 ? $body : null;
    }

    private function headers(Response $r, string $etag, string $src): Response
    {
        // an ERP picture name carries a content hash (p_<hex>) and an /assets file name changes with its content: the URL never changes its bytes
        $versioned = preg_match('/[0-9a-f]{16,}/i', $src) === 1;
        return $r->setHeader('Cache-Control', 'public, max-age=2592000' . ($versioned ? ', immutable' : ''))->setHeader('ETag', $etag)->setHeader('Vary', 'Accept');
    }

    private function fallback(string $original, string $why): Response
    {
        if (!self::$fallbackLogged) {
            self::$fallbackLogged = true;
            $this->logger?->warn('image resize unavailable: sending the original picture', ['reason' => $why]);
        }
        return Response::raw('', 'text/plain; charset=utf-8', 302)->setHeader('Location', $original)->setHeader('Cache-Control', 'no-store');
    }
}
