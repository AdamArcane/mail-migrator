<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class MailboxConnection
{
    public static function available(): bool
    {
        // The checkout can be updated while a worker still uses the previous schema.
        return Schema::hasTable('mailbox_connections');
    }

    public static function namesAvailable(): bool
    {
        return Schema::hasColumn('saved_destinations', 'display_name');
    }

    public static function oauthHost(string $provider): ?string
    {
        return match ($provider) {
            'google' => 'imap.gmail.com',
            'microsoft' => MicrosoftOAuth::HOST,
            default => str_starts_with($provider, CustomOAuthSource::PREFIX) ? CustomOAuthSource::find($provider)?->host : null,
        };
    }

    public static function find(?string $id): ?object
    {
        return $id === null ? null : DB::table('mailbox_connections')->where('id', $id)->first();
    }

    public static function create(array $mailbox): object
    {
        $id = (string) Str::uuid();
        DB::table('mailbox_connections')->insert($mailbox + ['id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return self::find($id);
    }

    public static function saved(): \Illuminate\Support\Collection
    {
        $names = self::namesAvailable() ? ['saved_destinations.display_name'] : [];
        $imapProfiles = DB::table('imap_source_profiles')->get(['id', 'name', 'host', 'security'])
            ->groupBy(fn (object $profile) => strtolower($profile->host).':'.$profile->security);
        $imapProfile = static function (object $mailbox) use ($imapProfiles): ?object {
            $matches = $imapProfiles->get(strtolower($mailbox->host).':'.$mailbox->security);

            return $matches?->count() === 1 ? $matches->first() : null;
        };
        if (! self::available()) {
            return DB::table('saved_destinations')->orderBy('host')->orderBy('login')->get([
                'id', 'host', 'login', DB::raw("'imap' AS provider"), DB::raw("'tls' AS security"), DB::raw('0 AS reconnect'),
                ...$names,
            ])->each(function (object $mailbox) use ($imapProfile): void {
                $mailbox->label = $imapProfile($mailbox)?->name ?? SupportedSourceProviders::GENERIC_IMAP;
            });
        }
        $providers = SupportedSourceProviders::labels();
        $oauthLabels = SupportedSourceProviders::configuredOAuthLabels();
        return DB::table('saved_destinations')->leftJoin('mailbox_connections', 'mailbox_connections.id', '=', 'saved_destinations.connection_id')
            ->orderBy('saved_destinations.host')->orderBy('saved_destinations.login')
            ->select('saved_destinations.id', 'saved_destinations.host', 'saved_destinations.login',
                'saved_destinations.provider', 'saved_destinations.security', 'saved_destinations.connection_id',
                'mailbox_connections.subject', 'mailbox_connections.google_refresh_token_expires_at', ...$names)
            ->selectRaw('mailbox_connections.google_refresh_token IS NOT NULL AS google_can_refresh')
            ->get()->each(function (object $mailbox) use ($providers, $oauthLabels, $imapProfile): void {
                $profile = $mailbox->provider === 'imap' ? $imapProfile($mailbox) : null;
                $profileOption = $profile ? 'imap-'.$profile->id : null;
                $mailbox->provider_option = isset($providers[$profileOption]) ? $profileOption : $mailbox->provider;
                $mailbox->label = $mailbox->provider === 'imap'
                    ? ($profile?->name ?? SupportedSourceProviders::GENERIC_IMAP)
                    : ($oauthLabels[$mailbox->provider] ?? 'OAuth');
                $mailbox->reconnect = $mailbox->provider !== 'imap' && (! GoogleCredentials::canRefresh($mailbox)
                    || self::oauthHost($mailbox->provider) !== $mailbox->host
                    || ! isset($providers[$mailbox->provider]));
            });
    }

    public static function destinationUsable(?object $mailbox): bool
    {
        return $mailbox !== null && ($mailbox->provider === 'imap' || self::oauthUsable($mailbox));
    }

    public static function save(object $mailbox, array $name = [], ?int $savedId = null): void
    {
        $imap = $mailbox->provider === 'imap';
        abort_unless($imap || GoogleCredentials::canRefresh($mailbox), 409, 'This authorization cannot be saved for future migrations.');
        if (! self::available()) {
            DB::table('saved_destinations')->upsert([
                'host' => $mailbox->host, 'login' => $mailbox->login, 'encrypted_password' => $mailbox->encrypted_password,
            ], ['login', 'host'], ['encrypted_password']);
            return;
        }
        $credentials = [
            'encrypted_password' => $imap ? $mailbox->encrypted_password : null,
            'connection_id' => $imap ? null : $mailbox->id,
        ];
        if ($savedId !== null) {
            abort_unless(DB::table('saved_destinations')->where('id', $savedId)->update($credentials + $name + [
                'host' => $mailbox->host, 'login' => $mailbox->login, 'provider' => $mailbox->provider, 'security' => $mailbox->security,
            ]) === 1, 404);
            return;
        }
        DB::table('saved_destinations')->upsert([
            'host' => $mailbox->host, 'login' => $mailbox->login, 'provider' => $mailbox->provider, 'security' => $mailbox->security,
        ] + $credentials + $name, ['login', 'host', 'provider', 'security'], [...array_keys($credentials), ...array_keys($name)]);
    }

    public static function oauthUsable(?object $mailbox): bool
    {
        return $mailbox !== null && $mailbox->provider !== 'imap' && self::oauthHost($mailbox->provider) === $mailbox->host
            && (GoogleCredentials::canRefresh($mailbox) || ($mailbox->google_token !== null
                && Carbon::parse($mailbox->google_token_expires_at)->gt(now()->addMinutes(5))));
    }

    public static function fresh(string $id): object
    {
        $query = DB::table('mailbox_connections')->where('id', $id);
        $mailbox = $query->first();
        if (! self::oauthUsable($mailbox)) {
            throw new TokenRefreshFailure(true, 'Mailbox');
        }
        if ($mailbox->google_token !== null && Carbon::parse($mailbox->google_token_expires_at)->gt(now()->addMinutes(5))) {
            return $mailbox;
        }
        $claim = (string) Str::uuid();
        if ((clone $query)->where('google_refresh_token', $mailbox->google_refresh_token)->where('google_token', $mailbox->google_token)
            ->where(fn (Builder $q) => $q->whereNull('google_refresh_claim_expires_at')->orWhere('google_refresh_claim_expires_at', '<=', now()))
            ->update(['google_refresh_claim' => $claim, 'google_refresh_claim_expires_at' => now()->addMinute()]) !== 1) {
            throw new TokenRefreshFailure(false, 'Mailbox');
        }
        $owned = $query->where('google_refresh_claim', $claim);
        try {
            $token = GoogleCredentials::exchange($mailbox->provider, Crypt::decryptString($mailbox->google_refresh_token),
                $mailbox->login, $mailbox->subject);
            if ((clone $owned)->where('google_refresh_claim_expires_at', '>', now())->update(GoogleCredentials::rotated($token)) !== 1) {
                throw new TokenRefreshFailure(false, 'Mailbox');
            }
            return self::find($id) ?? throw new TokenRefreshFailure(true, 'Mailbox');
        } catch (\Throwable $error) {
            $permanent = $error instanceof TokenRefreshFailure && $error->permanent;
            $owned->update($permanent ? GoogleCredentials::clear() : ['google_refresh_claim' => null, 'google_refresh_claim_expires_at' => null]);
            throw new TokenRefreshFailure($permanent, 'Mailbox');
        }
    }

    public static function discoverOAuthFolders(object $mailbox): array
    {
        $client = match ($mailbox->provider) {
            'google' => app(GoogleImapFolders::class),
            'microsoft' => app(MicrosoftImapFolders::class),
            default => new CustomOAuthImapFolders($mailbox->host),
        };
        return $client->discover($mailbox->login, Crypt::decryptString($mailbox->google_token));
    }

    public static function destinationScope(object $mailbox): array
    {
        return [
            'destination' => $mailbox->login, 'destination_host' => $mailbox->host,
            'destination_provider' => $mailbox->provider,
            'destination_port' => ImapEndpoint::port($mailbox->security), 'destination_security' => $mailbox->security,
        ] + (isset($mailbox->subject) ? ['destination_subject' => $mailbox->subject] : []);
    }

    public static function matchesDestination(object $mailbox, array $scope): bool
    {
        $defaults = ['destination_provider' => 'imap', 'destination_port' => 993, 'destination_security' => 'tls'];
        $scope += $defaults;
        foreach (self::destinationScope($mailbox) + ['destination_subject' => null] as $key => $value) {
            if (($scope[$key] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    public static function purge(): void
    {
        MigrationCredentialRetention::eligibleForCleanup(DB::table('migration_requests'))
            ->where(fn (Builder $q) => $q->where('expires_at', '<=', now())->orWhereIn('status', ['test_succeeded', 'cancelled']))
            ->where(fn (Builder $q) => $q->whereNotNull('source_mailbox_id')->orWhereNotNull('destination_mailbox_id')->orWhereNotNull('destination_draft_id'))
            ->update(['source_mailbox_id' => null, 'destination_mailbox_id' => null, 'destination_draft_id' => null]);
        DB::table('mailbox_connections')->where('created_at', '<=', now()->subMinutes(20))
            ->whereNotIn('id', DB::table('saved_destinations')->whereNotNull('connection_id')->select('connection_id'))
            ->whereNotIn('id', DB::table('migration_requests')->whereNotNull('source_mailbox_id')->select('source_mailbox_id'))
            ->whereNotIn('id', DB::table('migration_requests')->whereNotNull('destination_mailbox_id')->select('destination_mailbox_id'))
            ->whereNotIn('id', DB::table('migration_requests')->whereNotNull('destination_draft_id')->select('destination_draft_id'))
            ->delete();
    }
}
