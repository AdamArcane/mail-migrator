<?php

namespace App\Support;

use App\Http\GoogleConsentController;
use App\Http\ImapSourceController;
use App\Http\MicrosoftConsentController;
use Illuminate\Support\Facades\DB;

final class SupportedSourceProviders
{
    public const GENERIC_IMAP = 'Other email (IMAP)';

    // Only list providers with an implemented authorization handler.
    private const PROVIDERS = [
        'google' => ['name' => 'Google', 'controller' => GoogleConsentController::class],
        'microsoft' => ['name' => 'Microsoft 365 / Exchange Online', 'controller' => MicrosoftConsentController::class],
        'imap' => ['name' => self::GENERIC_IMAP, 'controller' => ImapSourceController::class],
    ];

    public static function labels(): array
    {
        $labels = array_map(fn (array $provider) => $provider['name'], array_filter(self::PROVIDERS, fn (array $provider) => $provider['controller']::enabled()));
        if (\App\Http\CustomOAuthConsentController::enabled()) {
            foreach (DB::table('custom_oauth_sources')->where('enabled', true)->orderBy('name')->get(['id', 'name']) as $profile) {
                $labels[CustomOAuthSource::PREFIX.$profile->id] = $profile->name;
            }
        }
        if (isset($labels['imap'])) {
            $fallback = $labels['imap'];
            unset($labels['imap']);
            foreach (DB::table('imap_source_profiles')->where('enabled', true)->orderBy('name')->get(['id', 'name']) as $profile) {
                $labels['imap-'.$profile->id] = $profile->name;
            }
            $labels['imap'] = $fallback;
        }
        return $labels;
    }

    public static function authorizer(string $provider): string
    {
        return str_starts_with($provider, 'imap-') ? ImapSourceController::class : self::PROVIDERS[$provider]['controller'];
    }

    public static function configuredOAuthLabels(): array
    {
        $labels = [
            'google' => self::PROVIDERS['google']['name'],
            'microsoft' => self::PROVIDERS['microsoft']['name'],
        ];
        foreach (DB::table('custom_oauth_sources')->get(['id', 'name']) as $profile) {
            $labels[CustomOAuthSource::PREFIX.$profile->id] = $profile->name;
        }

        return $labels;
    }
}
