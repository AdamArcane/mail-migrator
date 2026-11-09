<?php

namespace App\Support;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class CustomOAuthSource
{
    public const PREFIX = 'oauth-';

    public static function find(string $provider): ?object
    {
        return DB::table('custom_oauth_sources')->where('id', substr($provider, strlen(self::PREFIX)))->first();
    }

    public static function callbackUrl(object $profile): string
    {
        return rtrim(config('app.url'), '/').route('custom-oauth.callback', ['provider' => $profile->id], false);
    }

    public static function validUrl(string $url): bool
    {
        // Restrict dynamic requests to HTTPS hostnames on port 443. No URI
        // userinfo, alternate ports, fragments, or ambiguous path characters.
        return preg_match('#\Ahttps://([a-z0-9.-]+)(?:/[a-z0-9._~!$&()*+,;=:@%/-]*)?\z#iD', $url, $match)
            && ImapEndpoint::valid(strtolower($match[1]), 993, 'tls', 'validation');
    }

    public static function request(string $url): PendingRequest
    {
        if (! self::validUrl($url) || ! extension_loaded('curl')) {
            throw new \RuntimeException('Invalid OAuth endpoint.');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $address = app(ImapEndpoint::class)->resolve($host);
        return Http::acceptJson()->timeout(12)->connectTimeout(5)->withoutRedirecting()
            ->setHandler(new CurlHandler())
            ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$address]]]);
    }

    public static function validAccessToken(mixed $token): bool
    {
        return is_string($token) && (bool) preg_match('#^[a-z0-9._~+/-]+=*$#iD', $token);
    }

    public static function identity(object $profile, string $accessToken): ?array
    {
        $response = self::request($profile->userinfo_url)->withToken($accessToken)->get($profile->userinfo_url);
        if (! $response->successful()) {
            throw new TokenRefreshFailure(false, $profile->name);
        }
        $email = $response->json('email');
        $subject = $response->json('sub');
        if ($response->json('email_verified') !== true || ! is_string($email) || ! SourceMailbox::valid($email)
            || ! is_string($subject) || ! preg_match('/^[\x21-\x7e]{1,255}$/D', $subject)) {
            return null;
        }
        return ['email' => SourceMailbox::normalize($email), 'subject' => $subject];
    }

    public static function validIdToken(object $profile, mixed $token, string $nonce, string $subject): bool
    {
        // OIDC Core permits issuer validation via verified TLS for ID tokens
        // received directly from the configured token endpoint in code flow.
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+$/D', $token, $match)) {
            return false;
        }
        $payload = base64_decode(strtr($match[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true);

        return ($claims['iss'] ?? null) === $profile->issuer
            && ($claims['aud'] ?? null) === $profile->client_id
            && (! isset($claims['azp']) || $claims['azp'] === $profile->client_id)
            && ($claims['sub'] ?? null) === $subject
            && ($claims['nonce'] ?? null) === $nonce
            && is_int($claims['exp'] ?? null) && $claims['exp'] > now()->timestamp
            && (! isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf'] <= now()->timestamp + 60));
    }
}
