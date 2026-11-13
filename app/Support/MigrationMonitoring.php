<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MigrationMonitoring
{
    public const OPEN = ['active', 'rerun', 'stopping'];
    public const KINDS = ['monitor', 'monitor_final', 'monitor_manual'];
    public const NEEDS_ATTENTION = ['failed', 'expired_incomplete', 'rerun_failed'];

    public static function requests(): Builder
    {
        return DB::table('migration_requests')->where('status', 'test_succeeded')->whereNull('archived_at')
            ->where('start_policy', 'manual')->where('google_oauth', true);
    }

    public static function due(): Builder
    {
        $settings = MigrationFollowUpSettings::get();

        return self::requests()->whereNull('monitoring_attempt_id')->where('monitoring_due_at', '<=', now())
            ->where(fn (Builder $work) => $work
                ->where(fn (Builder $monitor) => $monitor->where('monitoring_status', 'active')
                    ->where('monitoring_ends_at', '>', now()->subMinutes($settings['final_grace_minutes'])))
                ->orWhere(fn (Builder $rerun) => $rerun->where('monitoring_status', 'rerun')
                    ->where('credentials_retained_until', '>', now())));
    }

    public static function authorized(string $id, ?string $attempt): Builder
    {
        return ($attempt === null ? self::due() : self::requests()
            ->whereIn('monitoring_status', self::OPEN)->where('monitoring_attempt_id', $attempt)
            ->whereExists(MigrationAttempt::live($attempt, $id)->selectRaw('1')))
            ->where('id', $id);
    }

    public static function withoutOpenMonitoring(Builder $query): Builder
    {
        return $query->where(fn (Builder $job) => $job->whereNull('monitoring_status')
            ->orWhereNotIn('monitoring_status', self::OPEN));
    }

    public static function scope(object $job): ?array
    {
        return TestJobScope::decode(DB::table('migration_attempts')->where('request_id', $job->id)
            ->where('id', $job->active_attempt_id)->whereIn('kind', ['copy', 'verify'])->where('status', 'succeeded')->value('scope'));
    }

    public static function canRecover(object $job, ?array $scope): bool
    {
        return config('migrator.start_policy') === 'manual'
            && $job->start_policy === 'manual' && $job->google_oauth && $job->archived_at === null
            && $job->status === 'test_succeeded' && in_array($job->monitoring_status, self::NEEDS_ATTENTION, true)
            && $job->monitoring_attempt_id === null && Carbon::parse($job->expires_at)->isFuture()
            && $scope !== null && TestJobScope::approved($scope);
    }

    public static function prepareRecovery(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $query = self::requests()->whereIn('monitoring_status', self::NEEDS_ATTENTION)
                ->whereNull('monitoring_attempt_id')->where('expires_at', '>', now())->where('id', $id);
            $job = (clone $query)->first();
            if ($job === null || ! self::canRecover($job, MigrationRetry::scope($id))) {
                return false;
            }
            $side = TestFailure::tryFrom($job->monitoring_failure ?? '')?->authenticationSide();
            $credentials = match ($side) {
                'source' => SourceConnection::clear(),
                'destination' => ['destination_password' => null]
                    + (MailboxConnection::available() ? ['destination_mailbox_id' => null, 'destination_draft_id' => null] : []),
                default => [],
            };

            return $query->where('active_attempt_id', $job->active_attempt_id)
                ->where('monitoring_status', $job->monitoring_status)
                ->update($credentials + ['status' => 'awaiting_start', 'approved_preflight_id' => null,
                    'queued_at' => null, 'updated_at' => now()]) === 1;
        });
    }

    public static function needsDestinationReconnect(object $job): bool
    {
        return $job->status === 'awaiting_start'
            && in_array($job->monitoring_status, self::NEEDS_ATTENTION, true)
            && $job->monitoring_failure === TestFailure::DestinationImapAuthenticationFailed->value
            && ($job->destination_draft_id ?? null) === null;
    }

    public static function retained(): Builder
    {
        return self::withoutOpenMonitoring(self::requests())->where('credentials_retained_until', '>', now());
    }

    public static function canStart(object $job): bool
    {
        $failure = TestFailure::tryFrom($job->monitoring_failure ?? '');
        if (config('migrator.start_policy') !== 'manual' || $job->start_policy !== 'manual'
            || ! $job->google_oauth || $job->archived_at !== null || $job->status !== 'test_succeeded'
            || ! isset($job->credentials_retained_until) || ! Carbon::parse($job->credentials_retained_until)->isFuture()
            || in_array($job->monitoring_status, self::OPEN, true)
            || $failure === TestFailure::ImapAuthenticationFailed || $failure?->authenticationSide() !== null) {
            return false;
        }
        $scope = self::scope($job);

        return $scope !== null && MigrationCredentialRetention::usable($job, $scope);
    }

    public static function start(string $id, ?int $hours): bool
    {
        return DB::transaction(function () use ($id, $hours): bool {
            $query = self::retained()->where('id', $id);
            $job = (clone $query)->first();
            if ($job === null || ! self::canStart($job)) {
                return false;
            }

            return $query->where('active_attempt_id', $job->active_attempt_id)->update([
                'monitoring_hours' => $hours,
                'monitoring_status' => $hours === null ? 'rerun' : 'active',
                'monitoring_ends_at' => $hours === null ? null : now()->addHours($hours),
                'monitoring_due_at' => now(), 'monitoring_attempt_id' => null,
                'monitoring_checked_at' => null, 'monitoring_copied' => 0, 'monitoring_failure' => null,
                'updated_at' => now(),
            ]) === 1;
        });
    }

    private static function closed(object $job, string $status, ?string $failure = null): array
    {
        $retain = $job->credentials_retained_until !== null
            && Carbon::parse($job->credentials_retained_until)->isFuture() && $failure !== 'connection';

        return ($retain ? [] : MigrationCredentialRetention::release()) + [
            'monitoring_status' => $status, 'monitoring_due_at' => null, 'monitoring_attempt_id' => null,
            'monitoring_failure' => $failure, 'updated_at' => now(),
        ];
    }

    public static function stop(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $query = self::requests()->where('id', $id);
            $job = $query->first();
            if ($job === null || $job->monitoring_status === null) {
                return false;
            }
            if (! in_array($job->monitoring_status, ['active', 'rerun'], true)) {
                return true;
            }
            return $query->where('monitoring_status', $job->monitoring_status)->where('monitoring_attempt_id', $job->monitoring_attempt_id)
                ->update($job->monitoring_attempt_id === null
                    ? self::closed($job, 'stopped')
                    : ['monitoring_status' => 'stopping', 'updated_at' => now()]) === 1;
        });
    }

    public static function unavailable(string $id, bool $permanent): void
    {
        $query = self::due()->where('id', $id);
        $job = (clone $query)->first();
        if ($job === null) {
            return;
        }
        $manual = $job->monitoring_status === 'rerun';
        $end = Carbon::parse($manual ? $job->credentials_retained_until : $job->monitoring_ends_at);
        $final = ! $manual && $end->lte(now());
        $retryAt = now()->addMinutes(MigrationFollowUpSettings::get()['reconnect_minutes']);
        $query->where('monitoring_due_at', $job->monitoring_due_at)->update(match (true) {
            $permanent => self::closed($job, $manual ? 'rerun_failed' : ($final ? 'expired_incomplete' : 'failed'), 'connection'),
            default => ['monitoring_due_at' => $final ? $retryAt : $retryAt->min($end),
                'monitoring_failure' => 'connection_temporary', 'updated_at' => now()],
        });
    }

    public static function claim(string $id, string $attempt, string $scopeHash, ?object $destination): ?array
    {
        $query = self::due()->where('id', $id);
        $job = (clone $query)->first();
        if ($job === null) {
            return null;
        }
        $scope = self::scope($job);
        if ($scope === null || ! hash_equals(hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)), $scopeHash)
            || ! TestJobScope::approved($scope) || ! SourceConnection::matchesScope($job, $scope)) {
            self::unavailable($id, true);
            return null;
        }
        $secret = SourceConnection::isImap($job) ? $job->imap_password : $job->google_token;
        $oauth = ($scope['destination_provider'] ?? 'imap') !== 'imap';
        if ($secret === null || ($oauth && ($destination === null || $job->destination_mailbox_id !== $destination->id
                || ! MailboxConnection::matchesDestination($destination, $scope)))
            || (! $oauth && $job->destination_password === null)) {
            self::unavailable($id, true);
            return null;
        }

        $settings = MigrationFollowUpSettings::get();
        $manual = $job->monitoring_status === 'rerun';
        $end = $manual ? null : Carbon::parse($job->monitoring_ends_at);
        $kind = $manual ? 'monitor_manual' : ($end->lte(now()) ? 'monitor_final' : 'monitor');
        $limits = WorkerLimits::forRequest($job);
        $limits['max_seconds'] = min($limits['max_seconds'], $settings['pass_runtime_minutes'] * 60);
        if ($end !== null) {
            $remaining = (int) now()->diffInSeconds($end->addMinutes($settings['final_grace_minutes']), false);
            $limits['max_seconds'] = min($limits['max_seconds'], max(1, $remaining));
        }
        $credentials = [Crypt::decryptString($secret),
            Crypt::decryptString($oauth ? $destination->google_token : $job->destination_password)];
        $updated = $query->where('active_attempt_id', $job->active_attempt_id)
            ->where('google_connection_id', $job->google_connection_id)
            ->where(SourceConnection::isImap($job) ? 'imap_password' : 'google_token', $secret)
            ->where('destination_mailbox_id', $job->destination_mailbox_id)
            ->where('destination_password', $job->destination_password)
            ->update(['monitoring_attempt_id' => $attempt, 'monitoring_failure' => null, 'updated_at' => now()]);
        if ($updated !== 1) {
            return null;
        }
        MigrationAttempt::record($attempt, $id, $limits, $kind, scope: $scope);

        return $credentials;
    }

    public static function finish(object $attempt, ?int $copied, ?string $failure = null): void
    {
        $query = self::requests()->where('id', $attempt->request_id)->where('monitoring_attempt_id', $attempt->id);
        $job = (clone $query)->first();
        if ($job === null) {
            return;
        }
        $final = $attempt->kind === 'monitor_final';
        $counts = $copied === null ? [] : [
            'monitoring_copied' => $job->monitoring_copied + $copied, 'monitoring_checked_at' => now(),
        ];
        $updates = match (true) {
            $job->monitoring_status === 'stopping' => self::closed($job, 'stopped', $failure),
            $attempt->kind === 'monitor_manual' => self::closed($job, $failure === null ? 'rerun_complete' : 'rerun_failed', $failure),
            $final => self::closed($job, $failure === null ? 'expired' : 'expired_incomplete', $failure),
            $failure !== null => self::closed($job, 'failed', $failure),
            default => ['monitoring_attempt_id' => null, 'monitoring_failure' => null,
                'monitoring_due_at' => now()->addMinutes(MigrationFollowUpSettings::get()['interval_minutes'])->min(Carbon::parse($job->monitoring_ends_at)),
                'updated_at' => now()],
        };
        $query->update($counts + $updates);
        DB::table('migration_attempts')->where('id', $attempt->id)->where('status', 'running')->update([
            'status' => $failure === null ? 'succeeded' : 'failed', 'finished_at' => now(),
            'copied' => $copied, 'failure_reason' => $failure,
        ]);
    }

    public static function expireOverdue(): void
    {
        $grace = MigrationFollowUpSettings::get()['final_grace_minutes'];
        DB::transaction(function () use ($grace): void {
            $expired = self::requests()->whereNull('monitoring_attempt_id')
                ->where(fn (Builder $work) => $work
                    ->where(fn (Builder $monitor) => $monitor->where('monitoring_status', 'active')
                        ->where('monitoring_ends_at', '<=', now()->subMinutes($grace)))
                    ->orWhere(fn (Builder $rerun) => $rerun->where('monitoring_status', 'rerun')
                        ->where('credentials_retained_until', '<=', now())));
            foreach ($expired->get() as $job) {
                $expiredForRerun = $job->monitoring_status === 'rerun';
                (clone $expired)->where('id', $job->id)->update(self::closed($job,
                    $expiredForRerun ? 'rerun_failed' : 'expired_incomplete',
                    $expiredForRerun ? 'retention_expired' : 'deadline'));
            }
        });
    }
}
