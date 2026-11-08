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

    public static function retrySource(string $id): ?string
    {
        $attempt = \Illuminate\Support\Facades\DB::table('migration_attempts')->where('request_id', $id)->where('kind', 'copy')->orderBy('started_at')->orderBy('id')->first(['scope']);
        if ($attempt === null) {
            return null;
        }
        $scope = TestJobScope::decode($attempt->scope);
        $source = $scope['source'] ?? \Illuminate\Support\Facades\DB::table('migration_requests')->where('id', $id)->value('expected_source_email');
        // Legacy unscoped attempts retain their verified connection snapshot.
        // A missing identity must never reopen unrestricted account selection.
        if (($scope['source_provider'] ?? 'google') === 'imap') {
            abort_unless(SourceConnection::validScope($scope), 409, 'The original IMAP endpoint needs operator review.');
            return $scope['source'];
        }
        abort_unless(self::valid($source), 409, 'The original source mailbox needs operator review.');
        return self::normalize($source);
    }

    public static function reviewToken(string $id, object $connection): string
    {
        $identity = $connection->google_connection_id ?? $connection->google_token;
        return hash_hmac('sha256', $id."\0".$connection->google_authorized_email."\0".$identity, (string) config('app.key'));
    }
}
