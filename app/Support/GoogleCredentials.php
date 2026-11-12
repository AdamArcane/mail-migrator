<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class GoogleCredentials
{
    public static function clear(): array
    {
        return array_fill_keys([
            'google_token', 'google_token_expires_at', 'google_refresh_token',
            'google_refresh_token_expires_at', 'google_refresh_claim', 'google_refresh_claim_expires_at',
        ], null);
    }

    public static function afterFailure(?object $job): array
    {
        if ($job === null || ! $job->google_oauth || $job->google_connection_id === null
            || ! \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture()
            || ! SourceMailbox::matches($job->expected_source_email, $job->google_authorized_email)
            || ! self::canRefresh($job)) {
            return self::clear();
        }
        return ['google_token' => null, 'google_token_expires_at' => null,
            'google_refresh_claim' => null, 'google_refresh_claim_expires_at' => null];
    }

    public static function canRefresh(object $job): bool
    {
        $hasToken = $job->google_can_refresh ?? ! empty($job->google_refresh_token);
        return $hasToken && (empty($job->google_refresh_token_expires_at)
            || Carbon::parse($job->google_refresh_token_expires_at)->isFuture());
    }

    public static function usable(object $job): bool
    {
        return SourceMailbox::matches($job->expected_source_email ?? null, $job->google_authorized_email ?? null)
            && (self::canRefresh($job) || (! empty($job->google_token_expires_at)
                && Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5))));
    }

    public static function whereUsable(Builder $query): Builder
    {
        return $query->where(fn ($valid) => $valid
            ->where(fn ($access) => $access->whereNotNull('google_token')->where('google_token_expires_at', '>', now()->addMinutes(5)))
            ->orWhere(fn ($refresh) => $refresh->whereNotNull('google_refresh_token')
                ->where(fn ($expires) => $expires->whereNull('google_refresh_token_expires_at')->orWhere('google_refresh_token_expires_at', '>', now()))));
    }

    private static function eligible(string $id, ?string $attempt, bool $monitoring): Builder
    {
        $query = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)->whereNull('archived_at')
            ->where(fn ($provider) => $provider->whereIn('source_provider', ['google', 'microsoft'])->orWhere('source_provider', 'like', 'oauth-%'))->whereColumn('expected_source_email', 'google_authorized_email');
        if ($monitoring) {
            return $query->whereIn('id', MigrationMonitoring::authorized($id, $attempt)->select('id'));
        }
        $query->where('expires_at', '>', now());
        if ($attempt === null) {
            return $query->whereIn('status', ['awaiting_start', 'test_requested', 'verify_requested', 'preflight_requested', 'preflight_ready', 'test_failed', 'preflight_failed']);
        }
        return $query->whereIn('status', ['test_running', 'preflight_running', 'verify_running'])->where('active_attempt_id', $attempt)
            ->whereExists(fn ($active) => $active->selectRaw('1')->from('migration_attempts')
                ->where('migration_attempts.id', $attempt)->whereColumn('migration_attempts.request_id', 'migration_requests.id')
                ->whereColumn('migration_attempts.connection_id', 'migration_requests.google_connection_id')
                ->where('migration_attempts.status', 'running')->where('deadline_at', '>', now())->where('hard_deadline_at', '>', now()));
    }

    public function fresh(string $id, ?string $attempt = null, bool $monitoring = false): object
    {
        $eligible = self::eligible($id, $attempt, $monitoring);
        $job = $eligible->first();
        if ($job === null || ! SourceMailbox::valid($job->google_authorized_email)) {
            throw new TokenRefreshFailure(true);
        }
        if ($job->google_token !== null && $job->google_token_expires_at !== null
            && Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5))) {
            return $job;
        }
        if (! self::canRefresh($job) || $job->google_connection_id === null) {
            throw new TokenRefreshFailure(true);
        }
        $claim = (string) Str::uuid();
        $updated = (clone $eligible)->where('google_connection_id', $job->google_connection_id)
            ->where('google_refresh_token', $job->google_refresh_token)
            ->where(fn ($available) => $available->whereNull('google_refresh_claim_expires_at')->orWhere('google_refresh_claim_expires_at', '<=', now()))
            ->update(['google_refresh_claim' => $claim, 'google_refresh_claim_expires_at' => now()->addMinute()]);
        if ($updated !== 1) {
            throw new TokenRefreshFailure(false);
        }

        $provider = SourceConnection::label($job);
        try {
            $values = self::rotated(self::exchange($job->source_provider,
                Crypt::decryptString($job->google_refresh_token), $job->google_authorized_email, $job->oauth_subject));
            $saved = self::eligible($id, $attempt, $monitoring)->where('google_connection_id', $job->google_connection_id)
                ->where('google_refresh_claim', $claim)->where('google_refresh_claim_expires_at', '>', now())->update($values);
            if ($saved !== 1) {
                throw new TokenRefreshFailure(true);
            }
            return self::eligible($id, $attempt, $monitoring)->where('google_connection_id', $job->google_connection_id)->first()
                ?? throw new TokenRefreshFailure(true);
        } catch (\Throwable $error) {
            $failure = $error instanceof TokenRefreshFailure ? $error : new TokenRefreshFailure(false, $provider);
            $values = $failure->permanent ? self::clear() : ['google_refresh_claim' => null, 'google_refresh_claim_expires_at' => null];
            if ($failure->permanent && ! $monitoring && ! in_array($job->status, ['test_running', 'preflight_running', 'verify_running'], true)) {
                $values += ['status' => 'awaiting_start', 'queued_at' => null, 'destination_password' => null];
            }
            // Never invalidate a new connection that replaced this one during I/O.
            DB::table('migration_requests')->where('id', $id)->where('google_connection_id', $job->google_connection_id)
                ->whereNull('archived_at')
                ->where('google_refresh_claim', $claim)->update($values + ['updated_at' => now()]);
            throw $failure;
        }
    }

    public static function exchange(string $provider, string $refreshToken, string $login, ?string $subject): array
    {
        $microsoft = $provider === 'microsoft';
        $custom = str_starts_with($provider, CustomOAuthSource::PREFIX) ? CustomOAuthSource::find($provider) : null;
        if (str_starts_with($provider, CustomOAuthSource::PREFIX) && $custom === null) {
            throw new TokenRefreshFailure(true);
        }
        if ($custom !== null) {
            $response = CustomOAuthSource::request($custom->token_url)->asForm()->post($custom->token_url, [
                'client_id' => $custom->client_id,
                'client_secret' => Crypt::decryptString($custom->client_secret),
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ]);
        } else {
            $settings = OAuthSettings::get($microsoft ? 'microsoft' : 'google');
            if ($microsoft && ! MicrosoftOAuth::configured($settings)) {
                throw new TokenRefreshFailure(false);
            }
            $response = Http::asForm()->timeout(12)->withoutRedirecting()->post($microsoft ? MicrosoftOAuth::endpoint('token', $settings) : 'https://oauth2.googleapis.com/token', [
                'client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret'],
                'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken,
            ] + ($microsoft ? ['scope' => MicrosoftOAuth::SCOPE] : []));
        }
        if (! $response->successful()) {
            throw new TokenRefreshFailure($response->json('error') === 'invalid_grant');
        }
        $token = $response->json();
        if (! is_string($token['access_token'] ?? null) || ! preg_match('/^\S+$/D', $token['access_token'])
            || ! is_int($token['expires_in'] ?? null) || $token['expires_in'] <= 60
            || ($custom !== null && ! CustomOAuthSource::validAccessToken($token['access_token']))
            || ($microsoft ? ! MicrosoftOAuth::hasMailScope($token['scope'] ?? null)
                : ($custom === null && isset($token['scope']) && (! is_string($token['scope']) || ! in_array('https://mail.google.com/', explode(' ', $token['scope']), true))))
            || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || ! preg_match('/^\S+$/D', $token['refresh_token'])))
            || (isset($token['refresh_token_expires_in']) && (! is_int($token['refresh_token_expires_in']) || $token['refresh_token_expires_in'] <= 0))) {
            throw new TokenRefreshFailure(true);
        }
        if ($custom !== null) {
            $identity = CustomOAuthSource::identity($custom, $token['access_token']);
            if ($identity === null || $identity['subject'] !== $subject
                || ! SourceMailbox::matches($login, $identity['email'])) {
                throw new TokenRefreshFailure(true);
            }
        } elseif (! $microsoft) {
            $identity = Http::withToken($token['access_token'])->timeout(12)->withoutRedirecting()->get('https://openidconnect.googleapis.com/v1/userinfo');
            if (! $identity->successful()) {
                throw new TokenRefreshFailure(false);
            }
            if ($identity->json('email_verified') !== true || ! is_string($identity->json('email'))
                || ! SourceMailbox::matches($login, $identity->json('email'))) {
                throw new TokenRefreshFailure(true);
            }
        }
        return $token;
    }

    public static function rotated(array $token): array
    {
        $values = [
            'google_token' => Crypt::encryptString($token['access_token']),
            'google_token_expires_at' => now()->addSeconds(min($token['expires_in'], 3600) - 30),
            'google_refresh_claim' => null, 'google_refresh_claim_expires_at' => null, 'updated_at' => now(),
        ];
        if (isset($token['refresh_token'])) {
            $values['google_refresh_token'] = Crypt::encryptString($token['refresh_token']);
        }
        if (isset($token['refresh_token_expires_in'])) {
            $values['google_refresh_token_expires_at'] = now()->addSeconds($token['refresh_token_expires_in']);
        }
        return $values;
    }

    public static function purgeExpired(): void
    {
        MigrationCredentialRetention::eligibleForCleanup(DB::table('migration_requests')->where('expires_at', '<=', now()))->update(self::clear() + ['destination_password' => null, 'approved_preflight_id' => null]);
        DB::table('migration_requests')->where('google_refresh_token_expires_at', '<=', now())->update([
            'google_refresh_token' => null, 'google_refresh_token_expires_at' => null,
        ]);
    }
}
