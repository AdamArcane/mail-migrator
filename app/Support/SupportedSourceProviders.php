<?php

namespace App\Support;

use App\Http\GoogleConsentController;

final class SupportedSourceProviders
{
    // Only list providers with an implemented authorization handler.
    private const PROVIDERS = [
        'google' => ['name' => 'Google', 'controller' => GoogleConsentController::class],
    ];

    public static function labels(): array
    {
        return array_map(fn (array $provider) => $provider['name'], self::PROVIDERS);
    }

    public static function authorizer(string $provider): string
    {
        return self::PROVIDERS[$provider]['controller'];
    }
}
