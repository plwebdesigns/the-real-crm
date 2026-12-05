<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Mailgun signs webhook and inbound-route posts with HMAC-SHA256 of
 * the timestamp concatenated with the token. The body is not signed,
 * so a captured token can be reused with a different payload until it
 * expires. Each token is accepted once.
 */
final class MailgunWebhookSignature
{
    public const int MAX_SKEW_SECONDS = 900;

    public function matches(string $timestamp, string $token, string $signature): bool
    {
        $key = (string) config('services.mailgun.webhook_signing_key');

        if ($key === '' || $timestamp === '' || $token === '' || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.$token, $key);

        return hash_equals($expected, $signature);
    }

    public function timestampIsFresh(string $timestamp): bool
    {
        if ($timestamp === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        return abs(now()->getTimestamp() - (int) $timestamp) <= self::MAX_SKEW_SECONDS;
    }

    public function consume(string $token): bool
    {
        return Cache::add($this->cacheKey($token), true, now()->addSeconds(self::MAX_SKEW_SECONDS));
    }

    public function release(string $token): void
    {
        Cache::forget($this->cacheKey($token));
    }

    private function cacheKey(string $token): string
    {
        return 'mailgun-inbound-token:'.$token;
    }
}
