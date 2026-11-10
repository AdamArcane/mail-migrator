<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

final class MigrationPresentation
{
    public const FILTERS = ['attention' => 'Needs attention', 'active' => 'Active', 'waiting' => 'Waiting for connection', 'complete' => 'Complete', 'cancelled' => 'Cancelled', 'expired' => 'Expired'];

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
        $query->whereIn('status', $states);
        return in_array($filter, ['complete', 'cancelled'], true) ? $query : $query->where('expires_at', '>', now());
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
