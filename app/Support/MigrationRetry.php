<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationRetry
{
    public const READY = ['test_failed', 'preflight_failed', 'awaiting_start'];

    public static function eligibleScope(object $job, ?array $attemptedScope): ?array
    {
        if (! in_array($job->status, self::READY, true)) {
            return null;
        }

        $scope = $attemptedScope ?? ($job->status === 'awaiting_start' ? null : TestJobScope::decode($job->test_job_scope));

        return isset($scope['destination'], $scope['destination_host'], $scope['folders'])
            && is_array($scope['folders']) && TestJobScope::approved($scope) ? $scope : null;
    }

    public static function scope(string $id): ?array
    {
        return TestJobScope::decode(self::attempt($id)?->scope);
    }

    public static function attempt(string $id): ?object
    {
        return DB::table('migration_attempts')->where('request_id', $id)
            ->where('kind', 'copy')->whereNotNull('scope')->orderByDesc('started_at')->orderByDesc('id')->first();
    }
}
