<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SourceProviderInstructions
{
    public const MAX_LENGTH = 10000;

    public static function validProvider(string $provider): bool
    {
        if (in_array($provider, ['google', 'microsoft', 'imap'], true)) return true;
        if (str_starts_with($provider, 'imap-')) {
            $id = substr($provider, 5);
            return Str::isUuid($id) && DB::table('imap_source_profiles')->where('id', $id)->exists();
        }
        if (str_starts_with($provider, 'oauth-')) {
            $id = substr($provider, 6);
            return Str::isUuid($id) && DB::table('custom_oauth_sources')->where('id', $id)->exists();
        }
        return false;
    }

    public static function get(string $provider): ?string
    {
        return DB::table('source_provider_instructions')->where('provider', $provider)->value('markdown');
    }

    public static function forProviders(array $providers): array
    {
        if ($providers === []) return [];
        return DB::table('source_provider_instructions')->whereIn('provider', $providers)
            ->pluck('markdown', 'provider')->all();
    }

    public static function render(?string $markdown): string
    {
        return $markdown === null || trim($markdown) === '' ? '' : Str::markdown($markdown, [
            'html_input' => 'strip', 'allow_unsafe_links' => false,
        ]);
    }

    public static function editRoute(string $provider): string
    {
        if (in_array($provider, ['google', 'microsoft'], true)) {
            return route('admin.sources.oauth.edit', ['provider' => $provider], false);
        }
        if ($provider === 'imap') return route('admin.sources.imap.fallback', absolute: false);
        if (str_starts_with($provider, 'imap-')) {
            return route('admin.sources.imap.edit', ['id' => substr($provider, 5)], false);
        }
        return route('admin.sources.custom-oauth.edit', ['id' => substr($provider, 6)], false);
    }
}
