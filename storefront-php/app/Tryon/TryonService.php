<?php
declare(strict_types=1);

namespace Pratyangi\Tryon;

use Pratyangi\Http\ApiException;
use Pratyangi\Support\Logger;

/**
 * p26 AI try-on. The customer's photo and the saree's main photo go to the OpenAI image-edit API and the result comes back as a data URL.
 * NO STORAGE: the photos and the result live in memory only (the multipart body is built in memory, so not even a temp file exists);
 * nothing image-shaped is written to disk, the database or a log. tryon_usage keeps customer, sku, time, success, model and milliseconds only.
 * A try counts only when it succeeded. Limits: free tries per customer, successful tries per day for the whole site.
 */
final class TryonService
{
    public const PROMPT = 'Edit the first image: dress the person in the exact saree shown in the second image (same colour, border, pattern and drape). Keep the person\'s face, body, pose, skin tone and the background unchanged. Realistic photo. No text, no watermark.';
    public const TIMEOUT_SECONDS = 90;
    public const MAX_PHOTO_BYTES = 10485760;

    /**
     * @param \Closure(): \PDO $pdo
     * @param \Closure(string $url, list<string> $headers, string $body, int $timeout): array{status:int,body:string} $transport OpenAI call (tests pass a fake)
     * @param \Closure(string $url): ?string $fetch reads the saree picture from the ERP (tests pass a fake)
     * @param \Closure(string $sku): ?array{sku:string,imageUrl:string} $product an in-stock catalogue saree with a photo
     */
    public function __construct(
        private \Closure $pdo,
        private \Closure $transport,
        private \Closure $fetch,
        private \Closure $product,
        private ?string $key,
        private string $model,
        private string $quality,
        private int $freeTries,
        private int $dailyLimit,
        private ?Logger $logger = null,
    ) {
    }

    /** @return array{available:bool,left:int,total:int} */
    public function status(int $customerId): array
    {
        return ['available' => $this->key !== null, 'left' => max(0, $this->freeTries - $this->used($customerId)), 'total' => $this->freeTries];
    }

    /** @return array{image:string,left:int} image = data URL (png) */
    public function run(int $customerId, string $sku, string $photo): array
    {
        if ($this->key === null) {
            throw new ApiException(503, 'Try-on is not available right now.', errorCode: 'TRYON_OFF');
        }
        $type = strlen($photo) <= self::MAX_PHOTO_BYTES && strlen($photo) > 0 ? (@getimagesizefromstring($photo)['mime'] ?? '') : '';
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new ApiException(422, 'Please use a JPG, PNG or WebP photo up to 10 MB.', 'photo', errorCode: 'TRYON_BAD_PHOTO');
        }
        if ($this->used($customerId) >= $this->freeTries) {
            throw new ApiException(403, 'You have used all your free tries.', errorCode: 'TRYON_NO_TRIES');
        }
        if ($this->usedToday() >= $this->dailyLimit) {
            throw new ApiException(429, 'Try-on is very busy today. Try again tomorrow.', errorCode: 'TRYON_DAILY');
        }
        $p = ($this->product)($sku);
        $saree = $p === null ? null : ($this->fetch)($p['imageUrl']);
        if ($p === null || $saree === null) {
            throw new ApiException(404, 'This saree is not available for try-on right now.', 'sku', errorCode: 'TRYON_SAREE');
        }
        $started = microtime(true);
        $status = 0;
        $image = null;
        $refused = false;
        try {
            $boundary = 'pf' . bin2hex(random_bytes(12));
            $body = $this->multipart($boundary, $photo, $type, $saree);
            $reply = ($this->transport)('https://api.openai.com/v1/images/edits', ['Authorization: Bearer ' . $this->key, 'Content-Type: multipart/form-data; boundary=' . $boundary], $body, self::TIMEOUT_SECONDS);
            $status = $reply['status'];
            $json = json_decode($reply['body'], true);
            $b64 = is_array($json) ? ($json['data'][0]['b64_json'] ?? null) : null;
            if ($status === 200 && is_string($b64) && $b64 !== '') {
                $image = 'data:image/png;base64,' . $b64;
            } else {
                $code = is_array($json) ? (string) ($json['error']['code'] ?? '') : '';
                $refused = $status === 400 && (str_contains($code, 'moderation') || str_contains($code, 'content_policy') || str_contains($code, 'safety'));
            }
        } catch (\Throwable) {
            $status = 0; // timeout or network error
        } finally {
            unset($body, $reply, $json, $b64, $saree, $photo); // nothing image-shaped is kept
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $this->logger?->info('tryon', ['provider' => 'openai', 'status' => $status, 'ms' => $ms]); // never the images
        $this->record($customerId, $sku, $image !== null, $ms);
        if ($image === null) {
            if ($refused) {
                throw new ApiException(422, 'Please use a different photo.', 'photo', errorCode: 'TRYON_REFUSED');
            }
            throw new ApiException(503, 'Please try again.', errorCode: 'TRYON_BUSY', retrySafe: true);
        }
        return ['image' => $image, 'left' => max(0, $this->freeTries - $this->used($customerId))];
    }

    private function multipart(string $boundary, string $photo, string $type, string $saree): string
    {
        $field = static fn (string $n, string $v): string => "--$boundary\r\nContent-Disposition: form-data; name=\"$n\"\r\n\r\n$v\r\n";
        $file = static function (string $name, string $bytes, string $mime) use ($boundary): string {
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? 'jpg';
            return "--$boundary\r\nContent-Disposition: form-data; name=\"image[]\"; filename=\"$name.$ext\"\r\nContent-Type: $mime\r\n\r\n$bytes\r\n";
        };
        $sareeMime = @getimagesizefromstring($saree)['mime'] ?? 'image/jpeg';
        return $field('model', $this->model) . $field('prompt', self::PROMPT) . $field('quality', $this->quality) . $field('size', '1024x1536') . $field('n', '1')
            . (str_starts_with($this->model, 'gpt-image-1') ? $field('input_fidelity', 'high') : '')
            . $file('person', $photo, $type) . $file('saree', $saree, in_array($sareeMime, ['image/jpeg', 'image/png', 'image/webp'], true) ? $sareeMime : 'image/jpeg') . "--$boundary--\r\n";
    }

    private function used(int $customerId): int
    {
        $st = ($this->pdo)()->prepare('SELECT COUNT(*) FROM tryon_usage WHERE customer_id = ? AND success = 1');
        $st->execute([$customerId]);
        return (int) $st->fetchColumn();
    }

    private function usedToday(): int
    {
        return (int) ($this->pdo)()->query('SELECT COUNT(*) FROM tryon_usage WHERE success = 1 AND created_at >= CURDATE()')->fetchColumn();
    }

    private function record(int $customerId, string $sku, bool $ok, int $ms): void
    {
        ($this->pdo)()->prepare('INSERT INTO tryon_usage (customer_id, product_sku, success, model, ms) VALUES (?, ?, ?, ?, ?)')->execute([$customerId, $sku, $ok ? 1 : 0, $this->model, $ms]);
    }

    /** The default transport: plain cURL, no library. */
    public static function curl(string $url, array $headers, string $body, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $out === false ? 0 : $status, 'body' => is_string($out) ? $out : ''];
    }

    /** Reads the saree picture from the ERP (an address taken from our own catalogue, never from the request). */
    public static function fetchImage(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => 8388608]);
        $out = curl_exec($ch);
        $ok = $out !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && strlen((string) $out) > 0 && @getimagesizefromstring((string) $out) !== false;
        curl_close($ch);
        return $ok ? (string) $out : null;
    }
}
