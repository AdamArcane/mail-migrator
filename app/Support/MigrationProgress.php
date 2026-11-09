<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationProgress
{
    public static function report(string $request, string $attempt, ?int $total, ?int $copied): bool
    {
        if (($total !== null && ($total < 0 || $total > 999999999)) || ($copied !== null && ($copied < 0 || $copied > 999999999))) {
            return false;
        }
        if (($total === null) === ($copied === null)) {
            return false;
        }
        $query = MigrationAttempt::live($attempt, $request);
        if ($total !== null) {
            $query->where('phase', 'preview')->where(fn ($same) => $same->whereNull('messages_total')->orWhere('messages_total', $total));
            $values = ['messages_total' => $total];
        } else {
            $query->where('phase', 'copy')->where('messages_copied_progress', '<=', $copied);
            $values = ['messages_copied_progress' => $copied];
        }
        return $query->update($values + ['progress_updated_at' => now()]) === 1;
    }

    public static function forRequest(string $id): ?object
    {
        // Prior attempts remain in history while a retry awaits consent or approval.
        return DB::table('migration_attempts')->join('migration_requests', 'migration_requests.active_attempt_id', '=', 'migration_attempts.id')
            ->where('migration_requests.id', $id)->where('migration_attempts.request_id', $id)
            ->whereIn('migration_requests.status', ['test_running', 'test_succeeded', 'test_failed', 'pause_requested', 'paused', 'cancel_requested', 'cancelled'])
            ->first(['migration_attempts.status', 'migration_attempts.kind', 'phase', 'messages_total', 'messages_copied_progress', 'progress_updated_at', 'copied', 'failure_reason']);
    }
}
