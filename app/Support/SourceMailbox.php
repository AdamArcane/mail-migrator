<?php

namespace App\Support;

final class SourceMailbox
{
    public static function normalize(?string $email): ?string
    {
        return $email === null || trim($email) === '' ? null : strtolower(trim($email));
    }

    public static function valid(?string $email): bool
    {
        $email = self::normalize($email);

        // Account consent and operator approval are checked by the request flow.
        // This helper validates an address; it does not impose an account allowlist.
        return $email !== null && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    // Historical migration fallback only; never used to choose an OAuth account.
    public static function default(): ?string
    {
        $configured = self::normalize(config('google-oauth.test_email'));
        if (self::valid($configured)) {
            return $configured;
        }
        $sources = TestJobScope::sources();

        return count($sources) === 1 ? $sources[0] : null;
    }

    public static function matches(?string $expected, ?string $connected): bool
    {
        return self::normalize($expected) !== null && self::normalize($expected) === self::normalize($connected);
    }

    public static function reviewToken(string $id, object $connection): string
    {
        return hash_hmac('sha256', $id."\0".$connection->google_authorized_email."\0".$connection->google_token, (string) config('app.key'));
    }
}
