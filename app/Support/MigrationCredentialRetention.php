<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MigrationCredentialRetention
{
    public static function release(): array
    {
        return SourceConnection::clear() + ['destination_password' => null, 'credentials_retained_until' => null]
            + (MailboxConnection::available() ? ['destination_mailbox_id' => null, 'destination_draft_id' => null] : []);
    }

    public static function deadline(object $job, ?array $scope, int $hours): ?Carbon
    {
        return $hours > 0 && $scope !== null && self::usable($job, $scope) ? now()->addHours($hours) : null;
    }

    public static function usable(object $job, array $scope): bool
    {
        if (! TestJobScope::approved($scope) || ! SourceConnection::matchesScope($job, $scope)
            || ! (SourceConnection::isImap($job) ? SourceConnection::usable($job) : SourceConnection::canRefresh($job))) {
            return false;
        }
        if (($scope['destination_provider'] ?? 'imap') === 'imap') {
            return $job->destination_password !== null;
        }

        $destination = MailboxConnection::find($job->destination_mailbox_id ?? null);
        return $destination !== null && MailboxConnection::matchesDestination($destination, $scope)
            && GoogleCredentials::canRefresh($destination);
    }

    public static function eligibleForCleanup(Builder $query): Builder
    {
        return MigrationMonitoring::withoutOpenMonitoring($query)
            ->where(fn (Builder $job) => $job->whereNull('credentials_retained_until')->orWhere('credentials_retained_until', '<=', now()));
    }

    public static function purgeExpired(): void
    {
        $updated = MigrationMonitoring::withoutOpenMonitoring(DB::table('migration_requests'))
            ->where('credentials_retained_until', '<=', now())->update(self::release());
        if ($updated > 0 && MailboxConnection::available()) {
            MailboxConnection::purge();
        }
    }
}
