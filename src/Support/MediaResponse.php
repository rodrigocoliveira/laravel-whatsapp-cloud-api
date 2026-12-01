<?php

declare(strict_types=1);

namespace Multek\LaravelWhatsAppCloud\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves stored media without letting it run on the app's origin. The mime type of inbound media
 * comes from the contact, so anything outside the allowlist (HTML, SVG, ...) downloads instead,
 * and everything goes out under a CSP that blocks scripts. Routing and authorization stay in the app.
 */
class MediaResponse
{
    /** @var list<string> */
    public const INLINE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'video/mp4', 'application/pdf'];

    /**
     * The normalized mime type when browsers may render it inline, null when it must download.
     */
    public static function inlineType(?string $mimeType): ?string
    {
        $type = strtolower(trim(explode(';', (string) $mimeType)[0]));

        return str_starts_with($type, 'audio/') || in_array($type, self::INLINE_TYPES, true) ? $type : null;
    }

    public static function make(WhatsAppMessage $message, Request $request): Response
    {
        $path = $message->local_media_path;

        if ($path === null || $message->local_media_disk === null || ! Storage::disk($message->local_media_disk)->exists($path)) {
            throw new NotFoundHttpException;
        }

        $disk = Storage::disk($message->local_media_disk);
        $type = self::inlineType($message->media_mime_type);
        $size = $disk->size($path);
        $range = self::range((string) $request->header('Range'), $size);

        if ($range === false) {
            return new Response('', 416, ['Content-Range' => "bytes */{$size}"]);
        }

        // The filename is the contact's too: drop control characters and slashes before it reaches a header.
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '', (string) ($message->content['filename'] ?? '')) ?: basename($path);
        $response = $disk->response($path, $name, [
            'Content-Type' => $type ?? 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            // Same-origin iframes may preview PDFs.
            'X-Frame-Options' => 'SAMEORIGIN',
            // Chrome blocks its PDF viewer under `sandbox`.
            'Content-Security-Policy' => ($type === 'application/pdf' ? '' : 'sandbox; ')."default-src 'none'; frame-ancestors 'self'",
        ], $type !== null ? 'inline' : 'attachment');

        if ($range === null) {
            return $response;
        }

        // Safari only plays <video>/<audio> (and every browser only seeks) when ranges are honored.
        [$start, $end] = $range;
        $response->setStatusCode(206);
        $response->headers->set('Content-Length', (string) ($end - $start + 1));
        $response->headers->set('Content-Range', "bytes {$start}-{$end}/{$size}");

        /** @var StreamedResponse $response */
        $response->setCallback(function () use ($disk, $path, $start, $end): void {
            $stream = $disk->readStream($path);
            // ponytail: SEEK_CUR makes PHP read-and-discard on non-seekable streams (GCS); fine up to
            // media.max_size, redirect to a signed URL if large videos ever need fast seeking.
            fseek($stream, $start, SEEK_CUR);

            for ($left = $end - $start + 1; $left > 0 && ! feof($stream); $left -= strlen($chunk)) {
                echo $chunk = (string) fread($stream, min(8192, $left));
            }

            fclose($stream);
        });

        return $response;
    }

    /**
     * The single byte range a `Range` header asks for: null to send the whole file (no header, or
     * a multi-range we don't serve), false when it can't be satisfied.
     *
     * @return array{int, int}|false|null
     */
    private static function range(string $header, int $size): array|false|null
    {
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || $m[1].$m[2] === '') {
            return null;
        }

        [$start, $end] = $m[1] === ''
            ? [max(0, $size - (int) $m[2]), $size - 1] // suffix: the last N bytes
            : [(int) $m[1], $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1)];

        return $start > $end || $start >= $size ? false : [$start, $end];
    }
}
