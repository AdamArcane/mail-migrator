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
        $provider = $scope['destination_provider'] ?? 'imap';
        $port = $scope['destination_port'] ?? 993;
        $security = $scope['destination_security'] ?? 'tls';
        $host = $scope['destination_host'];
        $login = $scope['destination'];
        $destinationApproved = ($scope['managed_destination'] ?? false) === true
            ? is_string($provider) && is_int($port) && is_string($security) && is_string($host) && is_string($login)
                && ImapEndpoint::valid($host, $port, $security, $login)
                && ($provider === 'imap' || ($port === 993 && $host === MailboxConnection::oauthHost($provider) && SourceMailbox::valid($login)
                    && (! str_starts_with($provider, CustomOAuthSource::PREFIX)
                        || (is_string($scope['destination_subject'] ?? null) && preg_match('/^[\x21-\x7e]{1,255}$/D', $scope['destination_subject'])))))
            : $provider === 'imap' && $port === 993 && $security === 'tls' && (self::destinations()[$login] ?? null) === $host;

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
