<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationCancellation
{
    public const QUEUED = ['preflight_requested', 'preflight_ready', 'test_requested', 'verify_requested', 'paused'];
    public const RUNNING = ['preflight_running', 'test_running', 'verify_running'];

    public static function request(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
                ->where('start_policy', 'manual')->whereNull('archived_at')->first();
            if ($job === null) {
                return false;
            }
            if (in_array($job->status, ['cancel_requested', 'cancelled'], true)) {
                return true;
            }
            $pausing = $job->status === 'pause_requested';
            $running = $pausing || in_array($job->status, self::RUNNING, true);
            if (! $running && ! in_array($job->status, self::QUEUED, true)) {
                return false;
            }
            $attempt = $running ? DB::table('migration_attempts')->where('id', $job->active_attempt_id)
                ->where('request_id', $id)->where('status', $pausing ? 'pausing' : 'running')->first() : null;
            if ($running && $attempt === null) {
                return false;
            }
            $updated = DB::table('migration_requests')->where('id', $id)->where('status', $job->status)
                ->where('active_attempt_id', $job->active_attempt_id)->update(SourceConnection::clear() + [
                    'status' => $running ? 'cancel_requested' : 'cancelled',
                    'cancel_requested_at' => now(), 'cancelled_at' => $running ? null : now(),
                    'destination_password' => null, 'approved_preflight_id' => null,
                    'google_state_hash' => null, 'test_failure_reason' => TestFailure::Cancelled->value, 'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                return false;
            }
            if ($running) {
                DB::table('migration_attempts')->where('id', $attempt->id)->where('status', $pausing ? 'pausing' : 'running')->update([
                    'status' => 'cancelling', 'cancel_requested_at' => now(), 'valid_until' => null,
                ]);
            } else {
                // A ready or approved check is no longer reusable after cancellation.
                DB::table('migration_attempts')->where('request_id', $id)->where('kind', 'preflight')
                    ->where('status', 'succeeded')->update(['valid_until' => now()]);
            }
            return true;
        });
    }

    /** Host runner calls only after container, relays and staged secrets are gone. */
    public static function confirmStopped(string $requestId, string $attemptId): bool
    {
        return DB::transaction(function () use ($requestId, $attemptId): bool {
            $job = DB::table('migration_requests')->where('id', $requestId)
                ->where('active_attempt_id', $attemptId)->where('status', 'cancel_requested')->first();
            $attempt = DB::table('migration_attempts')->where('id', $attemptId)->where('request_id', $requestId)
                ->where('status', 'cancelling')->first();
            if ($job === null || $attempt === null) {
                return false;
            }
            DB::table('migration_attempts')->where('id', $attemptId)->where('status', 'cancelling')->update([
                'status' => 'cancelled', 'failure_reason' => TestFailure::Cancelled->value,
                'finished_at' => now(), 'valid_until' => null,
            ]);
            return DB::table('migration_requests')->where('id', $requestId)->where('active_attempt_id', $attemptId)
                ->where('status', 'cancel_requested')->update(SourceConnection::clear() + [
                    'status' => 'cancelled', 'cancelled_at' => now(), 'destination_password' => null,
                    'approved_preflight_id' => null, 'updated_at' => now(),
                ]) === 1;
        });
    }

    /** Dispatcher owns the host lock and has just removed all orphan workers. */
    public static function confirmAllStopped(): int
    {
        $count = 0;
        foreach (DB::table('migration_requests')->where('status', 'cancel_requested')->get() as $job) {
            $count += self::confirmStopped($job->id, $job->active_attempt_id) ? 1 : 0;
        }
        return $count;
    }
}
