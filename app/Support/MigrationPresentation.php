<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

final class MigrationPresentation
{
    public const FILTERS = ['attention' => 'Needs attention', 'active' => 'Active', 'waiting' => 'Waiting for connection', 'complete' => 'Complete', 'cancelled' => 'Cancelled', 'expired' => 'Expired'];

    private const FOLLOW_UP_ATTENTION = ['failed', 'expired_incomplete', 'rerun_failed'];

    public static function filter(Builder $query, string $filter): Builder
    {
        if ($filter === 'expired') {
            return $query->where('expires_at', '<=', now())->whereNotIn('status', ['test_succeeded', 'cancelled']);
        }
        $states = match ($filter) {
            'attention' => ['awaiting_start', 'preflight_ready', 'preflight_failed', 'test_failed', 'paused'],
            'active' => ['preflight_requested', 'preflight_running', 'test_requested', 'test_running', 'verify_requested', 'verify_running', 'cancel_requested', 'pause_requested'],
            'waiting' => ['awaiting_authorization'],
            'complete' => ['test_succeeded'],
            'cancelled' => ['cancelled'],
        };
        $followUpStates = match ($filter) {
            'active' => MigrationMonitoring::OPEN,
            'attention' => self::FOLLOW_UP_ATTENTION,
            default => [],
        };
        if ($followUpStates !== []) {
            return $query->where(fn (Builder $jobs) => $jobs
                ->where(fn (Builder $initial) => $initial->whereIn('status', $states)->where('expires_at', '>', now()))
                ->orWhere(fn (Builder $followUp) => $followUp->where('status', 'test_succeeded')->whereIn('monitoring_status', $followUpStates)));
        }
        $query->whereIn('status', $states);
        return match ($filter) {
            'complete' => MigrationMonitoring::withoutOpenMonitoring($query)
                ->where(fn (Builder $job) => $job->whereNull('monitoring_status')->orWhereNotIn('monitoring_status', self::FOLLOW_UP_ATTENTION)),
            'cancelled' => $query,
            default => $query->where('expires_at', '>', now()),
        };
    }

    public static function followUpStatus(object $job, ?string $attemptKind): ?array
    {
        if ($job->status !== 'test_succeeded' || ! isset($job->monitoring_status)) {
            return null;
        }

        return match ($job->monitoring_status) {
            'active' => self::activeMonitoringStatus($job, $attemptKind),
            'stopping' => ['Stopping · finishing current pass', 'progress'],
            'stopped' => [$job->monitoring_ends_at === null ? 'Rerun stopped' : 'Monitoring stopped', 'neutral'],
            'rerun' => [$job->monitoring_attempt_id === null ? 'Manual rerun queued' : 'Manual rerun running', 'progress'],
            'rerun_complete' => ['Manual rerun complete', 'ready'],
            'rerun_failed' => ['Manual rerun incomplete', 'attention'],
            'expired' => ['Monitoring expired · final check complete', 'ready'],
            'expired_incomplete' => ['Monitoring expired · final check incomplete', 'attention'],
            'failed' => ['Monitoring needs attention', 'attention'],
            default => null,
        };
    }

    private static function activeMonitoringStatus(object $job, ?string $attemptKind): array
    {
        $running = $job->monitoring_attempt_id !== null;
        $ended = $job->monitoring_ends_at !== null && Carbon::parse($job->monitoring_ends_at)->lte(now());
        $label = match (true) {
            $attemptKind === 'monitor_final' => 'Final check running',
            $ended && $running => 'Finishing current pass · final check pending',
            $ended => 'Final check pending',
            $running => 'Copying new mail',
            $job->monitoring_checked_at === null => 'Initial catch-up pending',
            default => 'Monitoring for new mail',
        };

        return [$label, 'progress'];
    }

    public static function status(object $job): array
    {
        if (! in_array($job->status, ['test_succeeded', 'cancelled'], true) && isset($job->expires_at) && \Illuminate\Support\Carbon::parse($job->expires_at)->isPast()) {
            return ['Expired or revoked', 'neutral'];
        }
        return match ($job->status) {
            'awaiting_authorization' => ['Awaiting authorization', 'neutral'],
            'awaiting_start' => SourceConnection::usable($job) ? ['Ready for setup', 'ready'] : ['Authorization needed', 'attention'],
            'preflight_requested' => ['Preflight queued', 'progress'],
            'preflight_running' => ['Checking migration', 'progress'],
            'preflight_ready' => ['Review preflight', 'ready'],
            'preflight_failed' => ['Preflight needs review', 'attention'],
            'test_requested' => ['Queued', 'progress'],
            'verify_requested' => ['Verification queued', 'progress'],
            'verify_running' => ['Verifying', 'progress'],
            'test_running' => ['In progress', 'progress'],
            'pause_requested' => ['Pausing', 'progress'],
            'paused' => ['Paused', 'attention'],
            'test_succeeded' => ['Complete', 'ready'],
            'test_failed' => ['Needs review', 'attention'],
            'cancel_requested' => ['Stopping', 'progress'],
            'cancelled' => ['Cancelled', 'neutral'],
            default => ['Pending', 'neutral'],
        };
    }
}
