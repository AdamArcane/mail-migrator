<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationRecord
{
    public const BUSY = ['preflight_running', 'test_running', 'verify_running', 'pause_requested', 'cancel_requested'];

    public static function canArchiveOrDelete(object $job): bool
    {
        return ! in_array($job->status, self::BUSY, true)
            && ! in_array($job->monitoring_status ?? null, MigrationMonitoring::OPEN, true);
    }

    public static function archive(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
                ->whereNull('archived_at')->first();
            if ($job === null || ! self::canArchiveOrDelete($job) || self::hasActiveAttempt($id)) return false;
            $release = $job->credentials_retained_until === null ? [] : MigrationCredentialRetention::release();
            return MigrationMonitoring::withoutOpenMonitoring(DB::table('migration_requests'))
                ->where('id', $id)->where('status', $job->status)->whereNull('archived_at')
                ->update(['archived_at' => now(), 'updated_at' => now()] + $release) === 1;
        });
    }

    public static function restore(string $id): bool
    {
        return DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->whereNotNull('archived_at')->update(['archived_at' => null, 'updated_at' => now()]) === 1;
    }

    public static function delete(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)->first();
            if ($job === null || ! self::canArchiveOrDelete($job) || self::hasActiveAttempt($id)) return false;
            $attemptIds = DB::table('migration_attempts')->where('request_id', $id)->pluck('id');
            if (DB::table('migration_requests')->where('id', $id)->where('status', $job->status)->delete() !== 1) return false;
            DB::table('migration_attempts')->where('request_id', $id)->delete();
            DB::table('source_connection_events')->where('request_id', $id)->delete();
            foreach ($attemptIds as $attemptId) {
                DB::table('notification_events')->where('event_key', 'migration:'.$attemptId)->delete();
            }
            return true;
        });
    }

    private static function hasActiveAttempt(string $id): bool
    {
        return DB::table('migration_attempts')->where('request_id', $id)
            ->whereIn('status', ['running', 'pausing', 'cancelling'])->exists();
    }
}
