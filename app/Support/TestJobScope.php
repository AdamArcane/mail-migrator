<?php

namespace App\Support;

final class TestJobScope
{
    public static function sources(): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', config('migrator.test_google_sources') ?: (config('google-oauth.test_email') ?? ''))),
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }

    public static function destinations(): array
    {
        $configured = json_decode(config('migrator.test_destinations'), true);
        if (! is_array($configured)) {
            return [];
        }

        return array_filter($configured, fn ($host, $email) =>
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && is_string($host) && preg_match('/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/Di', $host),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public static function folders(): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', config('migrator.test_folders'))),
            fn (string $folder) => preg_match('/^Arcane-IMAP-Test(?:[-_][A-Za-z0-9_-]{1,40})?$/D', $folder),
        )));
    }

    public static function decode(?string $scope): ?array
    {
        return $scope === null ? null : json_decode($scope, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function approved(array $scope): bool
    {
        return in_array($scope['source'], self::sources(), true)
            && (self::destinations()[$scope['destination']] ?? null) === $scope['destination_host']
            && $scope['folders'] !== []
            && array_diff($scope['folders'], self::folders()) === [];
    }
}
