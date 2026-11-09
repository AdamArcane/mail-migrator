<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SourceConnection
{
    public static function isImap(object $job): bool { return ($job->source_provider ?? 'google') === 'imap'; }
    public static function isCustomOAuth(object $job): bool
    {
        return str_starts_with($job->source_provider ?? '', CustomOAuthSource::PREFIX);
    }

    public static function label(object $job): string
    {
        return match ($job->source_provider ?? 'google') {
            'microsoft' => 'Microsoft 365',
            'imap' => 'IMAP',
            default => self::isCustomOAuth($job) ? 'OAuth' : 'Google',
        };
    }
    public static function canRefresh(object $job): bool { return ! self::isImap($job) && GoogleCredentials::canRefresh($job); }
    public static function clear(): array { return GoogleCredentials::clear() + ['imap_password' => null, 'imap_state_hash' => null]; }

    public static function matches(object $job, ?string $identity = null): bool
    {
        if (self::isImap($job)) {
            return isset($job->imap_login) && ImapEndpoint::valid($job->imap_host ?? '', (int) ($job->imap_port ?? 0), $job->imap_security ?? '', $job->imap_login)
                && $job->expected_source_email === $job->imap_login && $job->google_authorized_email === $job->imap_login
                && ($identity === null || $identity === $job->imap_login);
        }
        return SourceMailbox::valid($job->expected_source_email ?? null)
            && SourceMailbox::matches($job->expected_source_email ?? null, $job->google_authorized_email ?? null)
            && ($identity === null || SourceMailbox::matches($identity, $job->google_authorized_email ?? null));
    }

    public static function usable(object $job): bool
    {
        return self::isImap($job)
            ? self::matches($job) && (bool) ($job->imap_has_password ?? ! empty($job->imap_password))
            : GoogleCredentials::usable($job);
    }

    public static function whereUsable(Builder $query): Builder
    {
        return $query->where(fn ($source) => $source
            ->where(fn ($imap) => $imap->where('source_provider', 'imap')->whereNotNull('imap_password')
                ->whereNotNull('google_connection_id')->whereColumn('imap_login', 'google_authorized_email')->whereColumn('imap_login', 'expected_source_email'))
            ->orWhere(fn ($google) => GoogleCredentials::whereUsable($google->where(fn ($provider) => $provider->whereIn('source_provider', ['google', 'microsoft'])->orWhere('source_provider', 'like', 'oauth-%')))));
    }

    public function fresh(string $id, ?string $attempt = null): object
    {
        $job = DB::table('migration_requests')->where('id', $id)->first();
        if ($job === null || ! self::isImap($job)) return app(GoogleCredentials::class)->fresh($id, $attempt);
        if (! $job->google_oauth || $job->start_policy !== 'manual' || ! \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture()
            || ! self::usable($job) || $job->google_connection_id === null
            || ($attempt === null && ! in_array($job->status, ['awaiting_start', 'test_requested', 'preflight_requested', 'preflight_ready', 'test_failed', 'preflight_failed'], true))
            || ($attempt !== null && ! MigrationAttempt::live($attempt, $id)->exists())) {
            throw new TokenRefreshFailure(true, 'IMAP');
        }
        return $job;
    }

    public static function afterFailure(?object $job): array
    {
        if ($job === null || ! self::isImap($job)) return GoogleCredentials::afterFailure($job) + ['imap_password' => null, 'imap_state_hash' => null];
        return self::usable($job) && $job->google_connection_id !== null && \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture()
            ? GoogleCredentials::clear() + ['imap_state_hash' => null] : self::clear();
    }

    public static function purgeExpired(): void
    {
        GoogleCredentials::purgeExpired();
        DB::table('migration_requests')->where('expires_at', '<=', now())->update(['imap_password' => null, 'imap_state_hash' => null]);
    }

    public static function scope(object $job): array
    {
        if (self::isCustomOAuth($job)) {
            return [
                'source' => $job->google_authorized_email, 'source_provider' => $job->source_provider,
                'source_host' => CustomOAuthSource::find($job->source_provider)?->host,
                'source_port' => 993, 'source_security' => 'tls', 'source_subject' => $job->oauth_subject,
            ];
        }

        return ['source' => $job->google_authorized_email] + (self::isImap($job) ? [
            'source_provider' => 'imap', 'source_host' => $job->imap_host, 'source_port' => (int) $job->imap_port, 'source_security' => $job->imap_security,
        ] + (isset($job->imap_profile_id) ? ['source_profile_id' => $job->imap_profile_id] : []) : (($job->source_provider ?? 'google') === 'microsoft' ? [
            'source_provider' => 'microsoft', 'source_host' => MicrosoftOAuth::HOST, 'source_port' => 993, 'source_security' => 'tls',
        ] : []));
    }

    public static function validScope(array $scope): bool
    {
        $provider = $scope['source_provider'] ?? 'google';
        if (is_string($provider) && str_starts_with($provider, CustomOAuthSource::PREFIX)) {
            $profile = CustomOAuthSource::find($provider);
            return $profile !== null && is_string($scope['source'] ?? null) && SourceMailbox::valid($scope['source'])
                && ($scope['source_host'] ?? null) === $profile->host && ($scope['source_port'] ?? null) === 993
                && ($scope['source_security'] ?? null) === 'tls'
                && is_string($scope['source_subject'] ?? null) && preg_match('/^[\x21-\x7e]{1,255}$/D', $scope['source_subject']);
        }

        return match ($provider) {
            'imap' => isset($scope['source_host'], $scope['source_port'], $scope['source_security'], $scope['source'])
                && is_string($scope['source_host']) && is_int($scope['source_port']) && is_string($scope['source_security']) && is_string($scope['source'])
                && (! array_key_exists('source_profile_id', $scope) || (is_string($scope['source_profile_id']) && \Illuminate\Support\Str::isUuid($scope['source_profile_id'])))
                && ImapEndpoint::valid($scope['source_host'], $scope['source_port'], $scope['source_security'], $scope['source']),
            'microsoft' => SourceMailbox::valid($scope['source'] ?? null)
                && ($scope['source_host'] ?? null) === MicrosoftOAuth::HOST && ($scope['source_port'] ?? null) === 993
                && ($scope['source_security'] ?? null) === 'tls',
            'google' => SourceMailbox::valid($scope['source'] ?? null)
                && ($scope['source_host'] ?? 'imap.gmail.com') === 'imap.gmail.com' && ($scope['source_port'] ?? 993) === 993
                && ($scope['source_security'] ?? 'tls') === 'tls',
            default => false,
        };
    }

    public static function matchesScope(object $job, array $scope): bool
    {
        return self::validScope($scope) && self::matches($job, $scope['source'])
            && ($scope['source_provider'] ?? 'google') === ($job->source_provider ?? 'google')
            && (! self::isCustomOAuth($job) || ($scope['source_subject'] ?? null) === ($job->oauth_subject ?? null))
            && (! self::isImap($job) || (($scope['source_profile_id'] ?? null) === ($job->imap_profile_id ?? null) && $scope['source_host'] === $job->imap_host && $scope['source_port'] === (int) $job->imap_port && $scope['source_security'] === $job->imap_security));
    }

    public static function retryScope(string $id): ?array
    {
        $attempt = DB::table('migration_attempts')->where('request_id', $id)->where('kind', 'copy')->orderBy('started_at')->orderBy('id')->first();
        if ($attempt === null) return null;
        return TestJobScope::decode($attempt->scope) ?? ['source_provider' => 'google',
            'source' => DB::table('migration_requests')->where('id', $id)->value('expected_source_email')];
    }
}
