<?php

namespace App\Support;

final class TestJobScope
{
    public static function sources(): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($email) => strtolower(trim($email)), explode(',', config('migrator.test_google_sources') ?: (config('google-oauth.test_email') ?? ''))),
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

    public static function decode(?string $scope): ?array
    {
        return $scope === null ? null : json_decode($scope, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function approved(array $scope): bool
    {
        $destinationApproved = ($scope['managed_destination'] ?? false) === true
            ? MigrationDestination::validEndpoint($scope['destination_host'], $scope['destination'])
            : (self::destinations()[$scope['destination']] ?? null) === $scope['destination_host'];

        return SourceConnection::validScope($scope)
            && $destinationApproved
            && $scope['folders'] !== []
            && count($scope['folders']) <= SourceFolders::MAX_SELECTION
            && array_all($scope['folders'], fn ($folder) => is_string($folder) && SourceFolders::validName($folder))
            && CopyControls::valid($scope)
            && (! array_key_exists('folder_tree', $scope) || FolderPlan::validEditor($scope['folder_tree'], $scope['folders']))
            && (! array_key_exists('resolved_folder_plan', $scope)
                || (isset($scope['folder_tree']) && FolderPlan::validResolved($scope['resolved_folder_plan'], $scope['folders'])));
    }
}
