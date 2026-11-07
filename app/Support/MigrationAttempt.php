<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationAttempt
{
    // Longer than the runner's four bounded phases and systemd's 15-minute limit.
    public static function record(string $id, string $requestId): void
    {
        DB::table('migration_attempts')->insert([
            'id' => $id, 'request_id' => $requestId,
            'scope' => DB::table('migration_requests')->where('id', $requestId)->value('test_job_scope'),
            'status' => 'running', 'started_at' => now(), 'deadline_at' => now()->addMinutes(20),
        ]);
        DB::table('migration_requests')->where('id', $requestId)->update(['active_attempt_id' => $id]);
    }

    public static function recover(): int
    {
        return DB::transaction(function (): int {
            $attempts = DB::table('migration_attempts')->where('status', 'running')
                ->where('deadline_at', '<=', now())->get();
            foreach ($attempts as $attempt) {
                DB::table('migration_requests')->where('id', $attempt->request_id)
                    ->where('active_attempt_id', $attempt->id)->where('status', 'test_running')->update([
                        'status' => 'test_failed', 'test_failure_reason' => 'interrupted',
                        'google_token' => null, 'google_token_expires_at' => null,
                        'destination_password' => null, 'updated_at' => now(),
                    ]);
                DB::table('migration_attempts')->where('id', $attempt->id)->update([
                    'status' => 'failed', 'failure_reason' => 'interrupted', 'finished_at' => now(),
                ]);
            }

            return $attempts->count();
        });
    }
}
