<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MigrationVerification
{
    public const READY = ['test_failed', 'preflight_failed', 'preflight_ready', 'awaiting_start'];

    public static function originalScope(object $job): ?array
    {
        $copy = MigrationRetry::attempt($job->id);
        if ($copy === null || $copy->status !== 'failed' || $copy->messages_total === null
            || ($copy->copied ?? $copy->messages_copied_progress) < $copy->messages_total
            || ($copy->phase !== 'rerun' && ! in_array($copy->failure_reason, ['rerun_failed', 'verification_failed'], true))) {
            return null;
        }
        $scope = TestJobScope::decode($copy->scope);
        if ($scope === null || ! TestJobScope::approved($scope) || ! SourceConnection::matchesScope($job, $scope)
            || (isset($scope['folder_tree']) && ! isset($scope['resolved_folder_plan']))) {
            return null;
        }

        return $scope;
    }

    public static function eligible(object $job): ?array
    {
        if (! $job->google_oauth || $job->archived_at !== null || $job->start_policy !== 'manual'
            || ! in_array($job->status, self::READY, true) || ! Carbon::parse($job->expires_at)->isFuture()) {
            return null;
        }

        return self::originalScope($job);
    }

    public static function destination(object $job, array $scope): ?object
    {
        foreach (array_unique(array_filter([$job->destination_draft_id ?? null, $job->destination_mailbox_id ?? null])) as $id) {
            $connection = MailboxConnection::find($id);
            if (MailboxConnection::destinationUsable($connection) && MailboxConnection::matchesDestination($connection, $scope)) {
                return $connection;
            }
        }

        if (! ($scope['managed_destination'] ?? false)) {
            return null;
        }
        $oauth = ($scope['destination_provider'] ?? 'imap') !== 'imap';
        $saved = MailboxConnection::saved()->first(fn ($account) => ! $account->reconnect && MailboxConnection::matchesDestination($account, $scope));
        if ($saved === null) {
            return null;
        }

        return $oauth ? MailboxConnection::find($saved->connection_id)
            : DB::table('saved_destinations')->where('id', $saved->id)->first(['encrypted_password']);
    }

    /** The worker finished a comparison. Record the missing count, independent of copy statistics. */
    public static function finish(string $id, string $attempt, int $missing): bool
    {
        $check = MigrationAttempt::live($attempt, $id)->where('kind', 'verify')->where('phase', 'verify');
        if (! $check->exists()) {
            return false;
        }
        $job = DB::table('migration_requests')->where('id', $id)->where('status', 'verify_running')->where('active_attempt_id', $attempt);
        $complete = $missing === 0;
        $credentials = $complete ? SourceConnection::clear() : SourceConnection::afterFailure($job->first());
        if ($complete && MailboxConnection::available()) {
            $credentials += ['destination_mailbox_id' => null, 'destination_draft_id' => null];
        }
        if ($job->update($credentials + [
            'status' => $complete ? 'test_succeeded' : 'test_failed',
            'test_failure_reason' => $complete ? null : TestFailure::MessagesMissing->value,
            'destination_password' => null, 'updated_at' => now(),
        ]) !== 1) {
            return false;
        }
        DB::table('migration_attempts')->where('id', $attempt)->update([
            'status' => 'succeeded', 'finished_at' => now(), 'messages_total' => $missing,
        ]);

        return true;
    }
}
