<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationPause
{
    public static function request(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
                ->where('start_policy', 'manual')->whereNull('archived_at')->first();
            if ($job === null) return false;
            if (in_array($job->status, ['pause_requested', 'paused'], true)) return true;
            if (! in_array($job->status, ['test_requested', 'test_running'], true)) return false;

            $running = $job->status === 'test_running';
            $attempt = $running ? DB::table('migration_attempts')->where('id', $job->active_attempt_id)
                ->where('request_id', $id)->where('kind', 'copy')->where('status', 'running')->first() : null;
            if ($running && $attempt === null) return false;

            $updated = DB::table('migration_requests')->where('id', $id)->where('status', $job->status)
                ->where('active_attempt_id', $job->active_attempt_id)->update([
                    'status' => $running ? 'pause_requested' : 'paused', 'updated_at' => now(),
                ]);
            if ($updated !== 1) return false;
            if ($running) {
                DB::table('migration_attempts')->where('id', $attempt->id)->where('status', 'running')->update([
                    'status' => 'pausing', 'valid_until' => null,
                ]);
            }
            return true;
        });
    }

    /** Called only after the worker, relays and staged credentials are gone. */
    public static function confirmStopped(string $requestId, string $attemptId): bool
    {
        return DB::transaction(function () use ($requestId, $attemptId): bool {
            $job = DB::table('migration_requests')->where('id', $requestId)
                ->where('active_attempt_id', $attemptId)->where('status', 'pause_requested')->first();
            $attempt = DB::table('migration_attempts')->where('id', $attemptId)->where('request_id', $requestId)
                ->where('kind', 'copy')->where('status', 'pausing')->first();
            if ($job === null || $attempt === null) return false;
            DB::table('migration_attempts')->where('id', $attemptId)->where('status', 'pausing')->update([
                'status' => 'paused', 'finished_at' => now(), 'valid_until' => null,
            ]);
            return DB::table('migration_requests')->where('id', $requestId)->where('active_attempt_id', $attemptId)
                ->where('status', 'pause_requested')->update(['status' => 'paused', 'updated_at' => now()]) === 1;
        });
    }

    /** Dispatcher holds the host lock and has removed orphan workers. */
    public static function confirmAllStopped(): int
    {
        $count = 0;
        foreach (DB::table('migration_requests')->where('status', 'pause_requested')->get() as $job) {
            $count += self::confirmStopped($job->id, $job->active_attempt_id) ? 1 : 0;
        }
        return $count;
    }

    public static function resume(string $id): bool
    {
        return DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('start_policy', 'manual')->whereNull('archived_at')->where('status', 'paused')->where('expires_at', '>', now())
            ->update(['status' => 'awaiting_start', 'approved_preflight_id' => null,
                'destination_password' => null, 'queued_at' => null, 'updated_at' => now()]) === 1;
    }
}
