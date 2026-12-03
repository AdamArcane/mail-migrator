<?php

use App\Http\GoogleConsentController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Support\MigrationAttempt;
use App\Support\MigrationMonitoring;
use App\Support\MigrationCredentialRetention;
use App\Support\MigrationFollowUpSettings;
use App\Support\MigrationVerification;
use App\Support\MailboxConnection;
use App\Support\TestFailure;
use App\Support\TestInvitation;
use App\Support\TestJobScope;
use App\Support\EmailAlerts;
use App\Support\SourceMailbox;
use App\Support\SourceConnection;
use App\Support\TokenRefreshFailure;
use App\Support\WorkerLimits;
use App\Support\HostedCredits;
use App\Support\HostedWorkspace;

Artisan::command('migrator:notifications {--operations}', function (EmailAlerts $alerts): int {
    $operations = [];
    if ($this->option('operations')) {
        try {
            $operations = json_decode(stream_get_contents(STDIN, 16384), true, flags: JSON_THROW_ON_ERROR);
            $keys = array_keys($operations);
            $expected = array_keys(EmailAlerts::OPERATIONS);
            sort($keys);
            sort($expected);
            if ($keys !== $expected || count(array_filter($operations, 'is_bool')) !== count($operations)) {
                throw new \InvalidArgumentException('Invalid report.');
            }
        } catch (\Throwable) {
            $this->error('Invalid operational notification report.');
            return 1;
        }
    }
    $alerts->scan($operations);
    $sent = $alerts->deliver();
    $this->info('Notification check complete; '.$sent.' email(s) accepted by the mail server.');
    return 0;
})->purpose('Check migration and operational failures and deliver configured email alerts');

Artisan::command('migrator:invite {--google} {--source=}', function (): int {
    $policy = config('migrator.start_policy');

    if (! in_array($policy, ['manual', 'automatic'], true)) {
        $this->error('MIGRATOR_START_POLICY must be manual or automatic.');

        return 1;
    }

    $google = $this->option('google');
    if ($this->option('source') !== null) {
        $this->error('The recipient selects the source mailbox during authorization; omit --source.');
        return 1;
    }

    if ($google && ($policy !== 'manual' || ! GoogleConsentController::enabled())) {
        $this->error('Google test invitations require configured Google OAuth and manual start.');

        return 1;
    }

    ['id' => $id, 'token' => $token] = TestInvitation::issue($policy, $google);

    $this->line('Request: '.$id);
    $this->line(rtrim(config('app.url'), '/').route('invite', ['token' => $token], false));

    return 0;
})->purpose('Create a seven-day invitation for a test migration');

Artisan::command('migrator:start {id}', function (): int {
    $now = now();
    $updated = DB::table('migration_requests')
        ->where('id', $this->argument('id'))
        ->whereNull('archived_at')
        ->where('start_policy', 'manual')
        ->where('google_oauth', false)
        ->where('status', 'awaiting_start')
        ->where('expires_at', '>', $now)
        ->update(['status' => 'queued', 'queued_at' => $now, 'updated_at' => $now]);

    if ($updated !== 1) {
        $this->error('The request is missing, expired, or ineligible for manual start.');

        return 1;
    }

    $this->info('Mock request queued. No mailbox transfer will run.');

    return 0;
})->purpose('Queue an authorized test request under the manual policy');

Artisan::command('migrator:revoke {id}', function (): int {
    $now = now();
    $updated = MigrationMonitoring::withoutOpenMonitoring(DB::table('migration_requests'))
        ->where('id', $this->argument('id'))
        ->whereNull('archived_at')
        ->where('expires_at', '>', $now)
        ->update(MigrationCredentialRetention::release() + [
            'expires_at' => $now,
            'operator_invitation_token' => null,
            'google_state_hash' => null,
            'google_token' => null,
            'google_token_expires_at' => null,
            'destination_password' => null,
            'updated_at' => $now,
        ]);

    if ($updated !== 1) {
        $this->error('No active invitation matches that request.');

        return 1;
    }

    $this->info('Invitation and associated status access revoked.');

    return 0;
})->purpose('Revoke a test invitation and status access');

Artisan::command('migrator:imap-test {id} {action} {--copied=} {--skipped=} {--rerun-copied=} {--reason=} {--scope-hash=} {--attempt=} {--phase=} {--total=} {--folder-plan} {--folder-index=} {--folder-slot=} {--missing=} {--transfer-exit=}', function (): int {
    $action = $this->argument('action');
    $workerAttempt = (string) $this->option('attempt');
    if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $workerAttempt)) {
        $this->error('A valid worker attempt UUID is required.');
        return 1;
    }
    $id = $this->argument('id');
    if (HostedWorkspace::enabled()
        && (in_array($action, ['claim', 'claim-google'], true)
            || (in_array($action, ['claim-monitor', 'claim-verify'], true) && ! HostedCredits::charged($id)))) {
        $this->error('The request is not eligible for this hosted worker claim.');
        return 1;
    }
    $monitorClaim = $action === 'claim-monitor';
    $monitorRenewal = in_array($action, ['renew-token', 'renew-destination'], true)
        && MigrationAttempt::live($workerAttempt, $id)->whereIn('kind', MigrationMonitoring::KINDS)->exists();
    if ($monitorClaim) {
        try {
            $job = MigrationMonitoring::due()->where('id', $id)->first();
            if ($job === null) {
                return 1;
            }
            app(SourceConnection::class)->fresh($id, monitoring: true);
            $destination = isset($job->destination_mailbox_id) ? MailboxConnection::fresh($job->destination_mailbox_id) : null;
        } catch (TokenRefreshFailure $error) {
            MigrationMonitoring::unavailable($id, $error->permanent);
            return 1;
        }
        $credentials = DB::transaction(fn () => MigrationMonitoring::claim(
            $id, $workerAttempt, (string) $this->option('scope-hash'), $destination));
        if ($credentials === null) {
            return 1;
        }
        foreach ($credentials as $secret) {
            $this->output->writeln($secret, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
        }
        return 0;
    }
    $reason = $this->option('reason');
    if ($reason !== null && ($action !== 'failed' || TestFailure::tryFrom($reason) === null)) {
        $this->error('Invalid worker failure reason.');
        return 1;
    }
    $transferExit = $this->option('transfer-exit');
    $phase = $this->option('phase');
    if ($transferExit !== null) {
        if ($action !== 'failed' || ! in_array($phase, ['login', 'preview', 'copy', 'rerun', 'verify'], true)
            || ! preg_match('/^[1-9][0-9]{0,2}$/D', $transferExit) || (int) $transferExit > 255) {
            $this->error('Invalid transfer exit status.');
            return 1;
        }
        $reason = TestFailure::fromTransferExit((int) $transferExit)?->value ?? $reason;
    }
    if ($action === 'preflight-succeeded') {
        $plan = null;
        if ($this->option('folder-plan')) {
            $json = stream_get_contents(STDIN, \App\Support\FolderPlan::MAX_BYTES + 1);
            if ($json === false || strlen($json) > \App\Support\FolderPlan::MAX_BYTES) return 1;
            $plan = json_decode($json, true, 8);
            if (! is_array($plan)) return 1;
        }
        return \App\Support\MigrationPreflight::finish($this->argument('id'), $workerAttempt, $plan) ? 0 : 1;
    }
    $claimStatus = match ($action) {
        'claim-google' => 'awaiting_start',
        'claim-queued-google' => 'test_requested',
        'claim-preflight-google' => 'preflight_requested',
        'claim-verify' => 'verify_requested',
        default => null,
    };
    if ($claimStatus !== null || $action === 'renew-token') {
        if ($claimStatus !== null) {
            $candidate = DB::table('migration_requests')->where('id', $this->argument('id'))
                ->whereNull('archived_at')
                ->where('status', $claimStatus);
            if ($action === 'claim-google') {
                $candidate->whereNull('operator_invitation_token')->whereNull('test_job_scope');
                if (MailboxConnection::available()) {
                    $candidate->where('operator_source', false);
                }
            }
            if (! $candidate->exists()) {
                $this->error('The request is not eligible for this claim.');
                return 1;
            }
        }
        try {
            app(SourceConnection::class)->fresh($this->argument('id'), $action === 'renew-token' ? $workerAttempt : null, $monitorRenewal);
        } catch (TokenRefreshFailure $error) {
            $this->error($error->getMessage());
            return 1;
        }
    }
    $destination = null;
    if (in_array($action, ['claim-queued-google', 'claim-preflight-google', 'claim-verify', 'renew-destination'], true)) {
        $query = $monitorRenewal ? MigrationMonitoring::authorized($id, $workerAttempt)
            : DB::table('migration_requests')->where('id', $id)->whereNull('archived_at')->where('expires_at', '>', now());
        if ($action === 'renew-destination') {
            if (! MigrationAttempt::live($workerAttempt, $this->argument('id'))->exists()) {
                return 1;
            }
            if (! $monitorRenewal) {
                $query->where('active_attempt_id', $workerAttempt);
            }
        } else {
            $query->where('status', $claimStatus);
        }
        $job = $query->first();
        if (isset($job->destination_mailbox_id)) {
            try {
                $destination = MailboxConnection::fresh($job->destination_mailbox_id);
            } catch (TokenRefreshFailure $error) {
                if ($error->permanent && $action !== 'renew-destination') {
                    $query->where('destination_mailbox_id', $job->destination_mailbox_id)
                        ->update(['status' => 'awaiting_start', 'approved_preflight_id' => null, 'queued_at' => null, 'updated_at' => now()]);
                }
                return 1;
            }
        }
    }

    $transition = function () use ($destination, $claimStatus, $reason): int {
        $attempt = (string) $this->option('attempt');
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $attempt)) {
            $this->error('A valid worker attempt UUID is required.');
            return 1;
        }
        $now = now();
        $request = DB::table('migration_requests')
            ->where('id', $this->argument('id'))
            ->whereNull('archived_at')
            ->where('start_policy', 'manual');
        $action = $this->argument('action');

        if (str_starts_with($action, 'claim') && DB::table('migration_attempts')->where('id', $attempt)->exists()) {
            $this->error('This attempt ID has already been used.');
            return 1;
        }
        if ($action === 'cancel-check') {
            return DB::table('migration_requests')->where('id', $this->argument('id'))
                ->where('active_attempt_id', $attempt)->where('status', 'cancel_requested')->exists() ? 0 : 1;
        }
        if ($action === 'cancel-ack') {
            return \App\Support\MigrationCancellation::confirmStopped($this->argument('id'), $attempt) ? 0 : 1;
        }
        if ($action === 'pause-check') {
            return DB::table('migration_requests')->where('id', $this->argument('id'))
                ->where('active_attempt_id', $attempt)->where('status', 'pause_requested')->exists() ? 0 : 1;
        }
        if ($action === 'pause-ack') {
            return \App\Support\MigrationPause::confirmStopped($this->argument('id'), $attempt) ? 0 : 1;
        }
        if ($action === 'progress') {
            $total = $this->option('total');
            $copied = $this->option('copied');
            foreach ([$total, $copied] as $count) {
                if ($count !== null && ! preg_match('/^[0-9]{1,9}$/D', $count)) {
                    return 1;
                }
            }
            return \App\Support\MigrationProgress::report($this->argument('id'), $attempt,
                $total === null ? null : (int) $total, $copied === null ? null : (int) $copied) ? 0 : 1;
        }
        if (in_array($action, ['preflight-folder', 'folder-progress'], true)) {
            $phase = $action === 'preflight-folder' ? 'preview' : (string) $this->option('phase');
            $index = $this->option('folder-index') ?? '';
            $slot = $this->option('folder-slot') ?? '';
            if (! preg_match('/^[0-9]{1,3}$/D', $index) || ! preg_match('/^[0-9]{1,3}$/D', $slot)) {
                return 1;
            }
            return \App\Support\MigrationProgress::reportFolder($this->argument('id'), $attempt, $phase, (int) $index, (int) $slot) ? 0 : 1;
        }
        if ($action === 'verify-finished') {
            $missing = $this->option('missing');
            return preg_match('/^[0-9]{1,9}$/D', $missing ?? '')
                && MigrationVerification::finish($this->argument('id'), $attempt, (int) $missing) ? 0 : 1;
        }
        if (in_array($action, ['check', 'heartbeat', 'metadata', 'renew-token', 'renew-destination'], true)) {
            if ($action === 'heartbeat') {
                $phase = $this->option('phase');
                if ($phase !== null && ! in_array($phase, ['login', 'preview', 'copy', 'rerun', 'verify'], true)) {
                    return 1;
                }
                $kind = MigrationAttempt::live($attempt, $this->argument('id'))->value('kind');
                if (($phase === 'verify') !== ($kind === 'verify') || ($kind === 'preflight' && in_array($phase, ['copy', 'rerun'], true))) {
                    return 1;
                }
                return MigrationAttempt::heartbeat($attempt, $this->argument('id'), $phase) ? 0 : 1;
            }
            $active = MigrationAttempt::live($attempt, $this->argument('id'))->first();
            if ($active === null) {
                return 1;
            }
            if ($action === 'metadata') {
                $limits = json_decode($active->limits, true, flags: JSON_THROW_ON_ERROR);
                $activeScope = TestJobScope::decode($active->scope);
                $plan = $activeScope['resolved_folder_plan'] ?? null;
                if ($plan !== null) $limits['resolved_folder_plan'] = $plan;
                $limits['folders'] = $activeScope['folders'] ?? [];
                $this->line(json_encode($limits + ['hard_deadline' => strtotime($active->hard_deadline_at), 'kind' => $active->kind,
                    'monitor_after_copy' => $active->kind === 'copy' && $request->whereNotNull('monitoring_hours')->exists()], JSON_THROW_ON_ERROR));
            } elseif ($action === 'renew-destination') {
                $job = $request->where(in_array($active->kind, MigrationMonitoring::KINDS, true) ? 'monitoring_attempt_id' : 'active_attempt_id', $attempt)->first();
                $scope = TestJobScope::decode($active->scope);
                if ($destination === null || $job === null || $job->destination_mailbox_id !== $destination->id || $scope === null
                    || ! MailboxConnection::matchesDestination($destination, $scope)) {
                    return 1;
                }
                $this->output->writeln(Crypt::decryptString($destination->google_token), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                $this->line((string) strtotime($destination->google_token_expires_at));
            } elseif ($action === 'renew-token') {
                $credentials = $request->first(['google_token', 'google_token_expires_at']);
                if ($credentials->google_token === null || $credentials->google_token_expires_at === null) {
                    return 1;
                }
                $this->output->writeln(Crypt::decryptString($credentials->google_token), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                $this->line((string) strtotime($credentials->google_token_expires_at));
            }
            return 0;
        }

        if ($claimStatus !== null) {
            $claim = $request->where('google_oauth', true)
                ->where('status', $claimStatus)->where('expires_at', '>', $now)
                ->where(fn ($credentials) => $credentials
                    ->where(fn ($imap) => $imap->where('source_provider', 'imap')->whereNotNull('imap_password'))
                    ->orWhere(fn ($google) => $google->where(fn ($provider) => $provider->whereIn('source_provider', ['google', 'microsoft'])->orWhere('source_provider', 'like', 'oauth-%'))->where('google_token_expires_at', '>', $now->copy()->addMinutes(5))));
            if ($action === 'claim-google') {
                // The direct runner is reserved for legacy CLI invitations.
                $claim->where('source_provider', 'google')->whereNull('operator_invitation_token')->whereNull('test_job_scope');
                if (MailboxConnection::available()) {
                    $claim->where('operator_source', false);
                }
            }
            $job = $claim->first();
            $imapSource = $job !== null && SourceConnection::isImap($job);
            $encrypted = $imapSource ? $job->imap_password : ($job->google_token ?? null);
            if ($encrypted === null) {
                $this->error('An eligible source connection is required.');

                return 1;
            }
            if (! SourceConnection::matches($job)) {
                $this->error('The mailbox connection changed and needs fresh operator approval.');
                return 1;
            }
            $claim->where('expected_source_email', $job->expected_source_email)
                ->where('google_authorized_email', $job->google_authorized_email);

            $password = null;
            $scope = null;
            if ($action !== 'claim-google') {
                $scope = TestJobScope::decode($job->test_job_scope);
                $expected = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
                if (($action === 'claim-preflight-google' && $scope === null)
                    || ($action === 'claim-verify' && ($scope === null || MigrationVerification::originalScope($job) !== $scope))
                    || ! hash_equals($expected, (string) $this->option('scope-hash'))
                    || ($scope !== null && (! TestJobScope::approved($scope)
                        || ! SourceConnection::matchesScope($job, $scope)))) {
                    $this->error('The queued test scope changed or is no longer approved.');

                    return 1;
                }
                $claim->where('test_job_scope', $job->test_job_scope);
                if (($scope['destination_provider'] ?? 'imap') !== 'imap') {
                    if ($destination === null || $job->destination_mailbox_id !== $destination->id
                        || ! MailboxConnection::matchesDestination($destination, $scope)) {
                        $this->error('The destination connection needs to be renewed.');
                        return 1;
                    }
                    $password = Crypt::decryptString($destination->google_token);
                    $claim->where('destination_mailbox_id', $destination->id);
                } elseif ($scope !== null) {
                    if (($scope['managed_destination'] ?? false) && $job->destination_password === null) {
                        $this->error('The queued test is missing its destination credential.');

                        return 1;
                    }
                    $password = $job->destination_password === null ? null : Crypt::decryptString($job->destination_password);
                    $claim->where('destination_password', $job->destination_password);
                }
            }
            $isPreflight = $action === 'claim-preflight-google';
            $isVerification = $action === 'claim-verify';
            if (! $isVerification && $scope !== null && ! ($scope['managed_destination'] ?? false)
                && ($isPreflight || \App\Support\MigrationPreflight::required($job))) {
                $secret = $password ?? stream_get_contents(STDIN, 2048);
                if ($secret === false || $secret === '' || strlen($secret) >= 2048) {
                    return 1;
                }
                $credentialVersion = hash_hmac('sha256', $secret, (string) config('app.key'));
                if (! $isPreflight) {
                    $checkedVersion = DB::table('migration_attempts')->where('id', $job->approved_preflight_id)->value('destination_version');
                    if (! is_string($checkedVersion) || ! hash_equals($checkedVersion, $credentialVersion)) {
                        DB::table('migration_attempts')->where('id', $job->approved_preflight_id)->update(['valid_until' => now()]);
                        DB::table('migration_requests')->where('id', $job->id)->where('status', 'test_requested')->update([
                            'status' => 'preflight_ready', 'approved_preflight_id' => null, 'updated_at' => now(),
                        ]);
                        $this->error('The destination credential changed. Repeat preflight.');
                        return 1;
                    }
                }
            }
            $plan = null;
            if (! $isPreflight && ! $isVerification && \App\Support\MigrationPreflight::required($job)) {
                $approved = \App\Support\MigrationPreflight::current($job);
                if ($approved === null) {
                    $this->error('A current, operator-approved preflight is required.');
                    return 1;
                }
                $plan = TestJobScope::decode($approved->scope)['resolved_folder_plan'] ?? null;
            }
            if (! $isPreflight && ! $isVerification && ! HostedCredits::covers($job->id)) {
                $claim->update([
                    'status' => 'preflight_ready', 'approved_preflight_id' => null, 'queued_at' => null, 'updated_at' => $now,
                ]);
                $this->error('A mailbox credit is required to start this migration.');
                return 1;
            }
            $monitorAfterCopy = ! $isPreflight && ! $isVerification && $job->monitoring_hours !== null;
            $limits = WorkerLimits::forRequest($job);
            $limits['retention_hours'] = ! $isPreflight && $scope !== null ? MigrationFollowUpSettings::get()['retention_hours'] : 0;
            $retainCredentials = $limits['retention_hours'] > 0;
            $limits['verify_live_source'] = $monitorAfterCopy || (! $isVerification && $retainCredentials);
            if ($isPreflight) {
                $limits['max_seconds'] = min($limits['max_seconds'], \App\Support\MigrationPreflight::RUN_SECONDS);
            }
            $token = Crypt::decryptString($encrypted);
            $updated = $claim->where($imapSource ? 'imap_password' : 'google_token', $encrypted)->where('google_connection_id', $job->google_connection_id)->update([
                'status' => $isVerification ? 'verify_running' : ($isPreflight ? 'preflight_running' : 'test_running'),
                'queued_at' => $now,
                'updated_at' => $now,
                'google_state_hash' => null,
                'google_token' => ! $imapSource && ($isPreflight || $limits['renewable']) ? $encrypted : null,
                'imap_password' => $imapSource ? $encrypted : null,
                'google_token_expires_at' => ! $imapSource && ($isPreflight || $limits['renewable']) ? $job->google_token_expires_at : null,
                'destination_password' => $isPreflight || $monitorAfterCopy || $retainCredentials ? $job->destination_password : null,
            ]);
            if ($updated === 1) {
                if (! $isPreflight && ! $isVerification) {
                    HostedCredits::recordClaim($job->id);
                }
                MigrationAttempt::record($attempt, $this->argument('id'), $limits, $isVerification ? 'verify' : ($isPreflight ? 'preflight' : 'copy'), $plan);
                if ($isPreflight && isset($credentialVersion)) {
                    DB::table('migration_attempts')->where('id', $attempt)->update(['destination_version' => $credentialVersion]);
                }
                $this->output->writeln($token, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                if ($password !== null) {
                    $this->output->writeln($password, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                }

                return 0;
            }
        } elseif ($action === 'claim') {
            $updated = $request->where('google_oauth', false)->where('status', 'awaiting_start')
                ->where('expires_at', '>', $now)
                ->update(['status' => 'test_running', 'queued_at' => $now, 'updated_at' => $now]);
        } elseif (in_array($action, ['succeeded', 'failed'], true)) {
            $active = MigrationAttempt::live($attempt, $this->argument('id'))->first();
            $kind = $active?->kind;
            if (in_array($kind, MigrationMonitoring::KINDS, true)) {
                $copied = $this->option('copied');
                if ($action === 'succeeded' && ($active->phase !== 'copy' || ! preg_match('/^[0-9]{1,9}$/D', $copied ?? ''))) {
                    return 1;
                }
                MigrationMonitoring::finish($active, $action === 'succeeded' ? (int) $copied : null,
                    $action === 'failed' ? ($reason ?? TestFailure::Interrupted->value) : null);
                return 0;
            }
            $job = (clone $request)->first();
            $monitorAfterCopy = $kind === 'copy' && $job?->monitoring_hours !== null && $active->scope !== null;
            $copyLimits = $kind === 'copy' ? json_decode($active->limits, true, flags: JSON_THROW_ON_ERROR) : [];
            $verifyLiveSource = $monitorAfterCopy || ($copyLimits['verify_live_source'] ?? false);
            $preflightAttempt = $kind === 'preflight';
            if (in_array($kind, ['preflight', 'verify'], true) && $action === 'succeeded') {
                return 1;
            }
            $result = [
                'status' => $preflightAttempt ? 'preflight_failed' : 'test_'.$action,
                'test_failure_reason' => $reason ?? ($action === 'failed' ? TestFailure::Interrupted->value : null),
                'updated_at' => $now,
            ];
            $counts = [$this->option('copied'), $this->option('skipped'), $this->option('rerun-copied')];
            if ($counts !== [null, null, null]) {
                if ($kind === 'verify' || ($action === 'succeeded' && ! $verifyLiveSource && $counts[2] !== '0')
                    || ! preg_match('/^[0-9]{1,9}$/D', $counts[0] ?? '')
                    || ! preg_match('/^[0-9]{1,9}$/D', $counts[1] ?? '')
                    || ! preg_match('/^[0-9]{1,9}$/D', $counts[2] ?? '')) {
                    $this->error('A verified result requires nonnegative copy and skip counts and a zero-copy rerun.');

                    return 1;
                }

                $result += [
                    'test_messages_copied' => (int) $counts[0],
                    'test_messages_skipped' => (int) $counts[1],
                    'test_rerun_copied' => (int) $counts[2],
                ];
            }

            $live = DB::table('migration_attempts')->where('id', $attempt)
                ->where('request_id', $this->argument('id'))->where('status', 'running')
                ->where('deadline_at', '>', $now)->where('hard_deadline_at', '>', $now)->exists();
            $activateMonitoring = $action === 'succeeded' && $monitorAfterCopy;
            $retainedUntil = $action === 'succeeded' && $kind === 'copy'
                ? MigrationCredentialRetention::deadline($job, TestJobScope::decode($active->scope), $copyLimits['retention_hours'] ?? 0) : null;
            if ($activateMonitoring) {
                $result += ['monitoring_status' => 'active', 'monitoring_due_at' => $now, 'monitoring_failure' => null,
                    'monitoring_ends_at' => $now->copy()->addHours($job->monitoring_hours)];
            } elseif ($action === 'succeeded' && $kind === 'copy' && in_array($job->monitoring_status, MigrationMonitoring::NEEDS_ATTENTION, true)) {
                $result += ['monitoring_status' => null, 'monitoring_failure' => null];
            }
            $credentials = match (true) {
                $activateMonitoring || $retainedUntil !== null => ['credentials_retained_until' => $retainedUntil]
                    + (MailboxConnection::available() ? ['destination_draft_id' => null] : []),
                $action === 'succeeded' => MigrationCredentialRetention::release(),
                default => SourceConnection::afterFailure($job) + ['destination_password' => null],
            };
            $updated = $live ? $request->where('active_attempt_id', $attempt)
                ->whereIn('status', ['test_running', 'preflight_running', 'verify_running'])->update($result + $credentials) : 0;
            if ($updated === 1) {
                DB::table('migration_attempts')->where('id', $attempt)->update([
                    'status' => $action, 'finished_at' => $now,
                    'failure_reason' => $result['test_failure_reason'],
                    'copied' => $result['test_messages_copied'] ?? null,
                    'skipped' => $result['test_messages_skipped'] ?? null,
                    'rerun_copied' => $result['test_rerun_copied'] ?? null,
                ]);
            }
        } else {
            $this->error('Expected a worker claim, check, heartbeat, metadata, renew-token, progress, preflight-succeeded, succeeded, or failed.');

            return 1;
        }

        if ($updated !== 1) {
            $this->error('The request is ineligible for this test worker transition.');

            return 1;
        }

        if ($action === 'claim') {
            MigrationAttempt::record($attempt, $this->argument('id'));
        }
        return 0;
    };
    try {
        $result = DB::transaction($transition);
    } catch (\PDOException $error) {
        // SQLite extended result codes retain the primary code in their low byte.
        if (in_array(((int) ($error->errorInfo[1] ?? 0)) & 255, [5, 6], true)) {
            return 75;
        }
        throw $error;
    }
    if ($result === 0 && $transferExit !== null) {
        // Dispatcher output is discarded, so retain validated fields in the daily file log.
        \Illuminate\Support\Facades\Log::channel('daily')->warning('IMAP transfer process exited unsuccessfully.', [
            'attempt' => $workerAttempt, 'phase' => $phase, 'exit_code' => (int) $transferExit, 'reason' => $reason,
        ]);
    }
    return $result;
})->purpose('Record a manual test worker transition');

Artisan::command('migrator:recover-tests', function (): void {
    $this->info('Recovered '.MigrationAttempt::recover().' interrupted attempt(s).');
})->purpose('Fail expired worker attempts without retrying mailbox copies');

Artisan::command('migrator:next-test', function (): void {
    MigrationAttempt::recover();
    MigrationMonitoring::expireOverdue();
    MigrationCredentialRetention::purgeExpired();
    SourceConnection::purgeExpired();
    if (DB::table('migration_requests')->whereIn('status', ['cancel_requested', 'pause_requested'])->exists()) {
        $this->line('cancel_cleanup');
        return;
    }
    $monitor = MigrationMonitoring::due()->orderBy('monitoring_due_at')->orderBy('id')->value('id');
    if ($monitor !== null) {
        $this->line($monitor);
        return;
    }
    $now = now();
    DB::table('migration_requests')->where('status', 'preflight_ready')
        ->whereNull('archived_at')
        ->whereIn('active_attempt_id', DB::table('migration_attempts')->where('kind', 'preflight')->where('valid_until', '<=', $now)->select('id'))
        ->update(['status' => 'awaiting_start', 'destination_password' => null, 'approved_preflight_id' => null, 'updated_at' => $now]);
    $cutoff = $now->copy()->addMinutes(5);
    $queued = DB::table('migration_requests')->where('google_oauth', true)
        ->where('start_policy', 'manual')->whereNull('archived_at')->whereIn('status', ['test_requested', 'preflight_requested', 'verify_requested']);
    foreach ((clone $queued)->get() as $candidate) {
        if (\Illuminate\Support\Carbon::parse($candidate->expires_at)->isPast() || ! SourceConnection::usable($candidate)) {
            DB::table('migration_requests')->where('id', $candidate->id)->whereNull('archived_at')->where('status', $candidate->status)
                ->where('google_connection_id', $candidate->google_connection_id)
                ->where('google_token', $candidate->google_token)->where('imap_password', $candidate->imap_password)
                ->update(SourceConnection::clear() + ['status' => 'awaiting_start', 'destination_password' => null, 'updated_at' => $now]);
        } elseif (isset($candidate->destination_mailbox_id) && ! MailboxConnection::oauthUsable(MailboxConnection::find($candidate->destination_mailbox_id))) {
            DB::table('migration_requests')->where('id', $candidate->id)->whereNull('archived_at')->where('status', $candidate->status)
                ->where('destination_mailbox_id', $candidate->destination_mailbox_id)->update([
                    'status' => 'awaiting_start', 'approved_preflight_id' => null, 'queued_at' => null, 'updated_at' => $now,
                ]);
        }
    }
    foreach ((clone $queued)->where('status', 'test_requested')->get() as $candidate) {
        if (\App\Support\MigrationPreflight::required($candidate) && \App\Support\MigrationPreflight::current($candidate) === null) {
            DB::table('migration_requests')->where('id', $candidate->id)->whereNull('archived_at')->where('status', 'test_requested')->update([
                'status' => 'awaiting_start', 'approved_preflight_id' => null,
                'destination_password' => null, 'updated_at' => now(),
            ]);
        }
    }
    $id = SourceConnection::whereUsable($queued->where('expires_at', '>', $now))
        ->orderBy('queued_at')->value('id');
    if ($id !== null) {
        $this->line($id);
    }
})->purpose('Find the next explicitly requested manual Google test');

Artisan::command('migrator:test-scope {id} {--monitor}', function (): int {
    $id = $this->argument('id');
    if ($this->option('monitor')) {
        $job = MigrationMonitoring::due()->where('id', $id)->first();
        if ($job === null) {
            return 1;
        }
        $scope = MigrationMonitoring::scope($job);
        if ($scope === null || ! TestJobScope::approved($scope) || ! SourceConnection::matchesScope($job, $scope)) {
            MigrationMonitoring::unavailable($id, true);
            $this->error('The approved follow-up scope is unavailable.');
            return 1;
        }
        $this->line(json_encode($scope, JSON_THROW_ON_ERROR));
        return 0;
    }

    $job = DB::table('migration_requests')->where('id', $id)
        ->where('start_policy', 'manual')->whereNull('archived_at')
        ->whereIn('status', ['awaiting_start', 'test_requested', 'preflight_requested', 'verify_requested'])->where('expires_at', '>', now())
        ->first();
    if ($job === null) {
        $this->error('No eligible manual test request.');

        return 1;
    }

    $scope = TestJobScope::decode($job->test_job_scope);
    if (($job->google_oauth && ! SourceConnection::matches($job))
        || ($scope !== null && (! TestJobScope::approved($scope)
            || ! SourceConnection::matchesScope($job, $scope)))) {
        $this->error('The configured mailbox or folder is no longer approved.');

        return 1;
    }

    $this->line(json_encode($scope, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Read the approved scope of an eligible migration or follow-up pass');

Artisan::command('migrator:test-source {id}', function (): int {
    $job = DB::table('migration_requests')->where('id', $this->argument('id'))
        ->where('start_policy', 'manual')->whereNull('archived_at')->whereIn('status', ['awaiting_start', 'test_requested', 'preflight_requested'])
        ->where('expires_at', '>', now())->where('source_provider', 'google')->first(['expected_source_email', 'google_oauth']);
    if ($job === null || ($job->google_oauth && ! SourceConnection::matches($job))) {
        $this->error('No eligible source mailbox for this request.');
        return 1;
    }
    $this->line($job->google_oauth ? $job->expected_source_email : 'null');
    return 0;
})->purpose('Read the verified source mailbox for the legacy direct runner');

require __DIR__.'/preflight-console.php';

Artisan::command('migrator:dispatch', function (): void {
    \App\Jobs\DispatchMigration::dispatch()->onConnection('database')->onQueue('migrations');
})->purpose('Queue one unique check for explicitly approved migration work');

Artisan::command('migrator:queue-health', function (): int {
    return DB::table('failed_jobs')->where('queue', 'migrations')->exists() ? 1 : 0;
})->purpose('Report unreviewed migration queue failures without exposing job payloads');

Artisan::command('migrator:runtime-health', function (): void {
    $this->line(json_encode(\App\Support\RuntimeHealth::report(), JSON_THROW_ON_ERROR));
});

Artisan::command('migrator:check-notifications', function (EmailAlerts $alerts): void {
    $alerts->scan(\App\Support\RuntimeHealth::report());
    $alerts->deliver();
})->purpose('Check scheduled migration alerts using Laravel runtime health');

\Illuminate\Support\Facades\Queue::looping(fn () => \App\Support\RuntimeHealth::heartbeat('queue'));
// queue:listen uses --once, which has no Looping event. Jobs also publish a beat.
\Illuminate\Support\Facades\Queue::before(fn () => \App\Support\RuntimeHealth::heartbeat('queue'));

\Illuminate\Support\Facades\Schedule::call(function (): void {
    \App\Support\RuntimeHealth::heartbeat('scheduler');
    Artisan::call('migrator:dispatch');
})->name('migration-dispatch')->everyFifteenSeconds()->withoutOverlapping(1);

\Illuminate\Support\Facades\Schedule::call(function (): void {
    MigrationMonitoring::expireOverdue();
    MigrationCredentialRetention::purgeExpired();
})->name('expire-migration-follow-up')->everyMinute()->withoutOverlapping(5);

\Illuminate\Support\Facades\Schedule::command('migrator:check-notifications')
    ->everyMinute()->withoutOverlapping(5);

Artisan::command('migrator:dev {action=start} {--host=127.0.0.1} {--port=8080} {--background}', function (): int {
    return (new \App\Support\DevelopmentRuntime)->command($this);
})->purpose('Start, stop or inspect the web app, Laravel queue and scheduler');

Artisan::command('migrator:hosted-invite {email}', function (): int {
    $email = strtolower(trim($this->argument('email')));
    if (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Enter a valid email address.');
        return 1;
    }
    $code = HostedWorkspace::invite($email);
    if ($code === null) {
        $this->error('Registration codes are available for new hosted installations.');
        return 1;
    }
    $this->line(route('hosted.register'));
    $this->line($code);
    $this->info('Share the registration page and one-time code privately with '.$email.'. The code expires in 24 hours.');
    return 0;
})->purpose('Invite the first administrator of a hosted installation');

Artisan::command('migrator:operator {email?} {--role= : admin or operator} {--disable : Disable access} {--password : Set or reset password}', function (): int {
    if (! $this->argument('email')) {
        $this->table(['Email', 'Role', 'Enabled'], \App\Models\Operator::orderBy('email')->get()->map(fn ($user) => [$user->email, $user->role, $user->enabled ? 'yes' : 'no'])->all());
        return 0;
    }
    $email = strtolower(trim($this->argument('email')));
    $role = $this->option('role');
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ($role !== null && ! in_array($role, ['admin', 'operator'], true))) {
        $this->error('Use a valid email and role (admin or operator).');
        return 1;
    }
    $existing = \App\Models\Operator::where('email', $email)->first();
    $password = null;
    if (! $existing || $this->option('password')) {
        $password = $this->secret('New password (at least 15 characters)');
        if (! is_string($password) || strlen($password) < 15 || strlen($password) > 72 || $password !== $this->secret('Confirm password')) {
            $this->error('Passwords must match and contain 15–72 characters.');
            return 1;
        }
    }
    return DB::transaction(function () use ($email, $role, $password): int {
        $user = \App\Models\Operator::where('email', $email)->first() ?? new \App\Models\Operator;
        $nextRole = $role ?? $user->role ?? 'operator';
        $enabled = ! $this->option('disable');
        if ($user->exists && $user->enabled && $user->role === 'admin' && (! $enabled || $nextRole !== 'admin')
            && \App\Models\Operator::where('role', 'admin')->where('enabled', true)->where('id', '!=', $user->id)->count() === 0) {
            $this->error('Cannot disable or demote the last enabled administrator.');
            return 1;
        }
        $user->email = $email;
        $user->role = $nextRole;
        $user->enabled = $enabled;
        if ($password !== null) { $user->password = $password; }
        $user->session_version = bin2hex(random_bytes(32));
        $user->save();
        $this->info('Operator saved. Existing sessions for this account have been revoked.');
        return 0;
    });
})->purpose('List or provision operator accounts; passwords are prompted securely');
