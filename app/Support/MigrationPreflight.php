<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationPreflight
{
    public const VALID_SECONDS = 1800;
    public const RUN_SECONDS = 900;

    public static function required(object $job): bool
    {
        if (HostedWorkspace::enabled() || isset(TestJobScope::decode($job->test_job_scope)['folder_tree'])) {
            return true;
        }
        return (bool) config('migrator.preflight_required', true)
            && $job->google_oauth && ($job->operator_invitation_token !== null || ($job->operator_source ?? false) || SourceConnection::isImap($job));
    }

    public static function binding(object $job): string
    {
        $scope = TestJobScope::decode($job->test_job_scope);
        if ($job->google_connection_id === null || $scope === null || ! TestJobScope::approved($scope)
            || ! SourceConnection::matchesScope($job, $scope)) {
            throw new \RuntimeException('Preflight scope or connection is no longer eligible.');
        }
        $provider = $scope['destination_provider'] ?? 'imap';
        $savedMailbox = DB::table('saved_destinations')->where('host', $scope['destination_host'])->where('login', $scope['destination']);
        if (MailboxConnection::available()) {
            $savedMailbox->where('provider', 'imap')->where('security', $scope['destination_security'] ?? 'tls');
        }
        $saved = $provider === 'imap' ? $savedMailbox->value('encrypted_password') : null;
        $destination = [];
        if ($provider !== 'imap') {
            $mailbox = MailboxConnection::find($job->destination_mailbox_id);
            if (! MailboxConnection::oauthUsable($mailbox) || ! MailboxConnection::matchesDestination($mailbox, $scope)) {
                throw new \RuntimeException('Destination authorization needs to be renewed.');
            }
            $destination = [$mailbox->id, GoogleCredentials::canRefresh($mailbox)];
        }
        // Do not bind a rotating access token or its decreasing lifetime.
        // VM credential files are versioned separately by the runner at claim.
        WorkerLimits::forRequest($job);
        return hash_hmac('sha256', json_encode(array_merge([
            $job->id, $job->google_connection_id, $job->google_authorized_email,
            $scope, $job->destination_password, $saved,
            (int) config('migrator.worker_max_run_seconds', 21600),
            (int) config('migrator.worker_max_bytes', 52428800),
            SourceConnection::canRefresh($job),
        ], SourceConnection::isImap($job) ? [$job->imap_password] : [], $destination), JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function current(object $job, ?string $id = null): ?object
    {
        $id ??= $job->approved_preflight_id;
        if ($id === null || ! SourceConnection::usable($job)) {
            return null;
        }
        $check = DB::table('migration_attempts')->where('id', $id)->where('request_id', $job->id)
            ->where('kind', 'preflight')->where('status', 'succeeded')
            ->where('valid_until', '>', now())->first();
        try {
            if ($check === null || ! hash_equals($check->preflight_binding, self::binding($job))) {
                return null;
            }
            $scope = TestJobScope::decode($job->test_job_scope);
            $plan = TestJobScope::decode($check->scope)['resolved_folder_plan'] ?? null;
            return ! isset($scope['folder_tree']) || FolderPlan::validResolved($plan, $scope['folders']) ? $check : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Record successful checks and queue the copy if the operator opted in. */
    public static function finish(string $id, string $attempt, ?array $plan = null): bool
    {
        return DB::transaction(function () use ($id, $attempt, $plan): bool {
            $check = MigrationAttempt::live($attempt, $id)->where('kind', 'preflight')
                ->where('phase', 'preview')->whereNotNull('messages_total')->first();
            $job = DB::table('migration_requests')->where('id', $id)->first();
            if ($check === null || $job === null || ! hash_equals($check->preflight_binding, self::binding($job))) {
                return false;
            }
            $scope = TestJobScope::decode($check->scope);
            if (isset($scope['folder_tree'])) {
                if (! FolderPlan::validResolved($plan, $scope['folders'])) return false;
                $previous = $scope['resolved_folder_plan'] ?? null;
                if ($previous !== null && ($previous['separator'] !== $plan['separator'] || $previous['namespace'] !== $plan['namespace']
                    || array_column($previous['paths'], 'target') !== array_column($plan['paths'], 'target'))) {
                    return false;
                }
                $scope['resolved_folder_plan'] = $plan;
            }
            $updated = DB::table('migration_requests')->where('id', $id)->where('active_attempt_id', $attempt)
                ->where('status', 'preflight_running')->update(['status' => 'preflight_ready', 'updated_at' => now()]);
            if ($updated !== 1) {
                return false;
            }
            DB::table('migration_attempts')->where('id', $attempt)->update([
                'scope' => json_encode($scope, JSON_THROW_ON_ERROR),
                'status' => 'succeeded', 'finished_at' => now(),
                'valid_until' => now()->addSeconds(self::VALID_SECONDS)->min(\Illuminate\Support\Carbon::parse($job->expires_at)),
            ]);
            if ($job->auto_start_after_preflight && $job->google_oauth && $job->start_policy === 'manual'
                && config('migrator.start_policy') === 'manual' && self::current($job, $attempt) !== null
                && HostedCredits::covers($id)) {
                DB::table('migration_requests')->where('id', $id)->update([
                    'status' => 'test_requested', 'approved_preflight_id' => $attempt, 'queued_at' => now(), 'updated_at' => now(),
                ]);
            }
            return true;
        }, 3);
    }
}
