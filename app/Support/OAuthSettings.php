<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class OAuthSettings
{
    public static function get(string $provider): array
    {
        $saved = self::saved($provider);
        return $saved === null ? config($provider.'-oauth') : [
            'client_id' => $saved->client_id,
            'tenant_id' => $saved->tenant_id,
            'client_secret' => Crypt::decryptString($saved->client_secret),
        ];
    }

    public static function saved(string $provider): ?object
    {
        return DB::table('oauth_settings')->where('provider', $provider)->first();
    }
}
