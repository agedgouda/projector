<?php

namespace App\Services\TranscriptWebhooks;

use Illuminate\Http\Request;

/**
 * Verifies a signature in the Standard Webhooks format (https://www.standardwebhooks.com/),
 * used by both Fathom and Granola: `webhook-signature` holds space-separated `v1,<base64>`
 * values, each an HMAC-SHA256 of `{webhook-id}.{webhook-timestamp}.{raw body}` keyed with the
 * base64-decoded part of a `whsec_` secret.
 */
class StandardWebhooksVerifier
{
    /**
     * How far webhook-timestamp may drift from now, in either direction, before the delivery
     * is treated as a replay.
     */
    public const TOLERANCE_SECONDS = 300;

    public function verify(Request $request, string $secret): bool
    {
        $id = $request->header('webhook-id');
        $timestamp = $request->header('webhook-timestamp');
        $signatureHeader = $request->header('webhook-signature');

        if (! is_string($id) || ! is_string($timestamp) || ! is_string($signatureHeader) || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);

        if ($key === false || $key === '') {
            return false;
        }

        $expected = self::sign($key, $id, $timestamp, $request->getContent());

        foreach (explode(' ', $signatureHeader) as $versionedSignature) {
            [$version, $signature] = array_pad(explode(',', $versionedSignature, 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function sign(string $key, string $id, string $timestamp, string $body): string
    {
        return base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }
}
