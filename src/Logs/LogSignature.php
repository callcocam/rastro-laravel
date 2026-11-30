<?php

namespace Callcocam\Rastro\Logs;

/**
 * How the central proves a logs request is its own: an HMAC-SHA256 of
 * `timestamp + path + ?query` (query only when there is one) with a secret
 * both sides derive from RASTRO_KEY. The central keeps that secret, never
 * the key; this site needs nothing new in its .env.
 */
class LogSignature
{
    public const MAX_AGE_SECONDS = 60;

    public static function secret(string $key): string
    {
        return hash_hmac('sha256', 'rastro-logs', $key);
    }

    public static function sign(string $secret, string $timestamp, string $pathAndQuery): string
    {
        return hash_hmac('sha256', $timestamp.$pathAndQuery, $secret);
    }

    public static function valid(string $key, string $timestamp, string $signature, string $pathAndQuery, ?int $now = null): bool
    {
        if ($key === '' || $signature === '' || preg_match('/^\d{9,12}$/', $timestamp) !== 1) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign(self::secret($key), $timestamp, $pathAndQuery), $signature);
    }
}
