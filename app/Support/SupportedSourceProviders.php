<?php

namespace App\Support;

use App\Http\GoogleConsentController;
use App\Http\ImapSourceController;
use App\Http\MicrosoftConsentController;

final class SupportedSourceProviders
{
    // Only list providers with an implemented authorization handler.
    private const PROVIDERS = [
        'google' => ['name' => 'Google', 'controller' => GoogleConsentController::class],
        'microsoft' => ['name' => 'Microsoft 365 / Exchange Online', 'controller' => MicrosoftConsentController::class],
        'imap' => ['name' => 'Other email (IMAP)', 'controller' => ImapSourceController::class],
    ];

    public static function labels(): array
    {
        return array_map(fn (array $provider) => $provider['name'], array_filter(self::PROVIDERS, fn (array $provider) => $provider['controller']::enabled()));
    }

    public static function authorizer(string $provider): string
    {
        return self::PROVIDERS[$provider]['controller'];
    }
}
