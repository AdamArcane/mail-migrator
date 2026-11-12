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

    /** The worker finished a comparison. Record the missing count, independent of copy statistics. */
    public static function finish(string $id, string $attempt, int $missing): bool
    {
        $check = MigrationAttempt::live($attempt, $id)->where('kind', 'verify')->where('phase', 'verify');
        $attemptRow = $check->first();
        if ($attemptRow === null) {
            return false;
        }
        $job = DB::table('migration_requests')->where('id', $id)->where('status', 'verify_running')->where('active_attempt_id', $attempt);
        $complete = $missing === 0;
        $retainedUntil = $complete
            ? MigrationCredentialRetention::deadline($job->first(), TestJobScope::decode($attemptRow->scope),
                json_decode($attemptRow->limits, true, flags: JSON_THROW_ON_ERROR)['retention_hours'] ?? 0) : null;
        $credentials = match (true) {
            $retainedUntil !== null => ['credentials_retained_until' => $retainedUntil]
                + (MailboxConnection::available() ? ['destination_draft_id' => null] : []),
            $complete => MigrationCredentialRetention::release(),
            default => SourceConnection::afterFailure($job->first()) + ['destination_password' => null],
        };
        if ($job->update($credentials + [
            'status' => $complete ? 'test_succeeded' : 'test_failed',
            'test_failure_reason' => $complete ? null : TestFailure::MessagesMissing->value,
            'updated_at' => now(),
        ]) !== 1) {
            return false;
        }
        DB::table('migration_attempts')->where('id', $attempt)->update([
            'status' => 'succeeded', 'finished_at' => now(), 'messages_total' => $missing,
        ]);

        return true;
    }
}
