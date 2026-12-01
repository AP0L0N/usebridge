<?php

namespace App\Services\Webhooks;

/**
 * Stripe-style signature (docs/API-WEBHOOKS.md "Verifying"): Bridge-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of
 * "<t>.<raw body>" keyed with the webhook secret>. Signed over the exact bytes sent, with a fresh t on every attempt.
 */
final class WebhookSigner
{
    public const HEADER = 'Bridge-Signature';

    public static function header(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** Receiver-side check (and the tests): the header's v1 matches and t is at most $tolerance seconds old. */
    public static function verify(string $secret, string $header, string $body, int $now, int $tolerance = 300): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] = $v;
        }
        $t = (int) ($parts['t'] ?? 0);
        if ($t <= 0 || abs($now - $t) > $tolerance || ! isset($parts['v1'])) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $parts['v1']);
    }
}
