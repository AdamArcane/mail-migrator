<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationAttempt
{
    public static function record(string $id, string $requestId, ?array $limits = null, string $kind = 'copy', ?array $plan = null, ?array $scope = null): void
    {
        $request = DB::table('migration_requests')->where('id', $requestId)->first();
        $limits ??= WorkerLimits::forRequest($request);
        $hardDeadline = now()->addSeconds($limits['max_seconds']);
        $scope = $scope === null ? $request->test_job_scope : json_encode($scope, JSON_THROW_ON_ERROR);
        if ($plan !== null) {
            $data = TestJobScope::decode($scope);
            $data['resolved_folder_plan'] = $plan;
            $scope = json_encode($data, JSON_THROW_ON_ERROR);
        }
        DB::table('migration_attempts')->insert([
            'id' => $id, 'request_id' => $requestId, 'kind' => $kind,
            'preflight_binding' => $kind === 'preflight' ? MigrationPreflight::binding($request) : null,
            'scope' => $scope, 'connection_id' => $request->google_connection_id,
            'limits' => json_encode($limits, JSON_THROW_ON_ERROR),
            'status' => 'running', 'started_at' => now(), 'hard_deadline_at' => $hardDeadline,
            'deadline_at' => now()->addSeconds(min(WorkerLimits::LEASE_SECONDS, $limits['max_seconds'])),
            'last_heartbeat_at' => now(),
        ]);
        if (! in_array($kind, MigrationMonitoring::KINDS, true)) {
            DB::table('migration_requests')->where('id', $requestId)->update(['active_attempt_id' => $id]);
        }
    }

    public static function live(string $id, string $requestId): \Illuminate\Database\Query\Builder
    {
        return DB::table('migration_attempts')->where('id', $id)->where('request_id', $requestId)
            ->where('status', 'running')->where('deadline_at', '>', now())->where('hard_deadline_at', '>', now())
            ->whereExists(fn ($request) => $request->selectRaw('1')->from('migration_requests')
                ->where('migration_requests.id', $requestId)->whereNull('migration_requests.archived_at')
                ->where(fn ($mode) => $mode
                    ->where(fn ($initial) => $initial->where('active_attempt_id', $id)->where('expires_at', '>', now())
                        ->where(fn ($kind) => $kind
                            ->where(fn ($copy) => $copy->where('migration_requests.status', 'test_running')->where('migration_attempts.kind', 'copy'))
                            ->orWhere(fn ($check) => $check->where('migration_requests.status', 'preflight_running')->where('migration_attempts.kind', 'preflight'))
                            ->orWhere(fn ($verify) => $verify->where('migration_requests.status', 'verify_running')->where('migration_attempts.kind', 'verify'))))
                    ->orWhere(fn ($monitor) => $monitor->where('monitoring_attempt_id', $id)
                        ->where('migration_requests.status', 'test_succeeded')->whereIn('monitoring_status', MigrationMonitoring::OPEN)
                        ->whereIn('migration_attempts.kind', MigrationMonitoring::KINDS)))
                ->where(fn ($source) => $source->where('google_oauth', false)->orWhereColumn('expected_source_email', 'google_authorized_email'))
                ->where(fn ($connection) => $connection
                    ->whereColumn('google_connection_id', 'migration_attempts.connection_id')
                    ->orWhere(fn ($legacy) => $legacy->whereNull('google_connection_id')->whereNull('migration_attempts.connection_id'))));
    }

    public static function heartbeat(string $id, string $requestId, ?string $phase = null): bool
    {
        $query = self::live($id, $requestId);
        $attempt = $query->first(['hard_deadline_at', 'phase']);
        if ($attempt === null) {
            return false;
        }
        $deadline = now()->addSeconds(WorkerLimits::LEASE_SECONDS)->min(\Illuminate\Support\Carbon::parse($attempt->hard_deadline_at));
        $values = ['deadline_at' => $deadline, 'last_heartbeat_at' => now(), 'phase' => $phase];
        if ($phase !== $attempt->phase) {
            $values += ['current_folder_index' => null, 'current_folder_slot' => null];
        }
        return $query->where('phase', $attempt->phase)->update($values) === 1;
    }

    public static function recover(): int
    {
        return DB::transaction(function (): int {
            $attempts = DB::table('migration_attempts')->where('status', 'running')
                ->where('deadline_at', '<=', now())->get();
            foreach ($attempts as $attempt) {
                if (in_array($attempt->kind, MigrationMonitoring::KINDS, true)) {
                    MigrationMonitoring::finish($attempt, null, 'interrupted');
                    continue;
                }
                $job = DB::table('migration_requests')->where('id', $attempt->request_id)->where('active_attempt_id', $attempt->id)->first();
                DB::table('migration_requests')->where('id', $attempt->request_id)
                    ->where('active_attempt_id', $attempt->id)->whereIn('status', ['test_running', 'preflight_running', 'verify_running'])->update(SourceConnection::afterFailure($job) + [
                        'status' => $attempt->kind === 'preflight' ? 'preflight_failed' : 'test_failed', 'test_failure_reason' => 'interrupted',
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
