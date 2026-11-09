<?php

namespace App\Support;

final class MicrosoftOAuth
{
    public const HOST = 'outlook.office365.com';
    public const SCOPE = 'https://outlook.office.com/IMAP.AccessAsUser.All';

    public static function configured(?array $settings = null): bool
    {
        $settings ??= OAuthSettings::get('microsoft');
        foreach (['tenant_id', 'client_id'] as $key) {
            $value = $settings[$key];
            if (! is_string($value) || ! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value)) {
                return false;
            }
        }
        return filled($settings['client_secret']);
    }

    public static function endpoint(string $action, ?array $settings = null): string
    {
        $settings ??= OAuthSettings::get('microsoft');
        return 'https://login.microsoftonline.com/'.strtolower($settings['tenant_id']).'/oauth2/v2.0/'.$action;
    }

    public static function hasMailScope(mixed $scopes): bool
    {
        return is_string($scopes) && (bool) array_intersect(explode(' ', $scopes), [
            self::SCOPE, 'https://outlook.office365.com/IMAP.AccessAsUser.All', 'IMAP.AccessAsUser.All',
        ]);
    }

    public static function identity(mixed $idToken, string $nonce, array $settings): ?string
    {
        // This ID token comes directly from the configured token endpoint over verified
        // TLS, as permitted by OIDC Core 3.1.3.7 for the authorization code flow.
        if (! is_string($idToken) || ! preg_match('/^[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/D', $idToken, $match)) {
            return null;
        }
        $payload = base64_decode(strtr($match[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true);
        $tenant = strtolower($settings['tenant_id']);
        $email = $claims['preferred_username'] ?? null;
        if (($claims['iss'] ?? null) !== 'https://login.microsoftonline.com/'.$tenant.'/v2.0'
            || ($claims['tid'] ?? null) !== $tenant
            || ($claims['aud'] ?? null) !== strtolower($settings['client_id'])
            || (isset($claims['azp']) && $claims['azp'] !== strtolower($settings['client_id']))
            || ($claims['nonce'] ?? null) !== $nonce
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= now()->timestamp
            || (isset($claims['nbf']) && (! is_int($claims['nbf']) || $claims['nbf'] > now()->timestamp + 60))
            || ! is_string($email) || ! SourceMailbox::valid($email)) {
            return null;
        }
        return SourceMailbox::normalize($email);
    }
}
