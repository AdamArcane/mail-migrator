<?php

use App\Http\GoogleConsentController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Support\MigrationAttempt;
use App\Support\TestFailure;
use App\Support\TestInvitation;
use App\Support\TestJobScope;
use App\Support\EmailAlerts;
use App\Support\SourceMailbox;
use App\Support\GoogleCredentials;
use App\Support\TokenRefreshFailure;
use App\Support\WorkerLimits;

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
    $updated = DB::table('migration_requests')
        ->where('id', $this->argument('id'))
        ->where('expires_at', '>', $now)
        ->update(GoogleCredentials::clear() + [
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

Artisan::command('migrator:imap-test {id} {action} {--copied=} {--skipped=} {--rerun-copied=} {--reason=} {--scope-hash=} {--attempt=} {--phase=} {--total=}', function (): int {
    $action = $this->argument('action');
    $workerAttempt = (string) $this->option('attempt');
    if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $workerAttempt)) {
        $this->error('A valid worker attempt UUID is required.');
        return 1;
    }
    if (in_array($action, ['claim-google', 'claim-queued-google', 'renew-token'], true)) {
        if ($action !== 'renew-token') {
            $candidate = DB::table('migration_requests')->where('id', $this->argument('id'))
                ->where('status', $action === 'claim-google' ? 'awaiting_start' : 'test_requested');
            if ($action === 'claim-google') {
                $candidate->whereNull('operator_invitation_token')->whereNull('test_job_scope');
            }
            if (! $candidate->exists()) {
                $this->error('The request is not eligible for this claim.');
                return 1;
            }
        }
        try {
            app(GoogleCredentials::class)->fresh($this->argument('id'), $action === 'renew-token' ? $workerAttempt : null);
        } catch (TokenRefreshFailure $error) {
            $this->error($error->getMessage());
            return 1;
        }
    }
    return DB::transaction(function (): int {
        $attempt = (string) $this->option('attempt');
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $attempt)) {
            $this->error('A valid worker attempt UUID is required.');
            return 1;
        }
        $now = now();
        $request = DB::table('migration_requests')
            ->where('id', $this->argument('id'))
            ->where('start_policy', 'manual');
        $action = $this->argument('action');

        if (str_starts_with($action, 'claim') && DB::table('migration_attempts')->where('id', $attempt)->exists()) {
            $this->error('This attempt ID has already been used.');
            return 1;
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
        if (in_array($action, ['check', 'heartbeat', 'metadata', 'renew-token'], true)) {
            if ($action === 'heartbeat') {
                $phase = $this->option('phase');
                if ($phase !== null && ! in_array($phase, ['login', 'preview', 'copy', 'rerun'], true)) {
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
                $this->line(json_encode($limits + ['hard_deadline' => strtotime($active->hard_deadline_at)], JSON_THROW_ON_ERROR));
            } elseif ($action === 'renew-token') {
                $credentials = $request->first(['google_token', 'google_token_expires_at']);
                if ($credentials->google_token === null || $credentials->google_token_expires_at === null) {
                    return 1;
                }
                $this->line(Crypt::decryptString($credentials->google_token));
                $this->line((string) strtotime($credentials->google_token_expires_at));
            }
            return 0;
        }

        if (in_array($action, ['claim-google', 'claim-queued-google'], true)) {
            $claim = $request->where('google_oauth', true)
                ->where('status', $action === 'claim-google' ? 'awaiting_start' : 'test_requested')->where('expires_at', '>', $now)
                ->where('google_token_expires_at', '>', $now->copy()->addMinutes(5));
            if ($action === 'claim-google') {
                // The direct runner is reserved for legacy CLI invitations.
                $claim->whereNull('operator_invitation_token')->whereNull('test_job_scope');
            }
            $job = $claim->first();
            $encrypted = $job->google_token ?? null;
            if ($encrypted === null) {
                $this->error('An eligible Google test request needs fresh browser consent.');

                return 1;
            }
            if (! SourceMailbox::valid($job->expected_source_email)
                || ! SourceMailbox::matches($job->expected_source_email, $job->google_authorized_email)) {
                $this->error('The mailbox connection changed and needs fresh operator approval.');
                return 1;
            }
            $claim->where('expected_source_email', $job->expected_source_email)
                ->where('google_authorized_email', $job->google_authorized_email);

            $password = null;
            if ($action === 'claim-queued-google') {
                $scope = TestJobScope::decode($job->test_job_scope);
                $expected = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
                if (! hash_equals($expected, (string) $this->option('scope-hash'))
                    || ($scope !== null && (! TestJobScope::approved($scope)
                        || ! SourceMailbox::matches($job->expected_source_email, $scope['source'] ?? null)))) {
                    $this->error('The queued test scope changed or is no longer approved.');

                    return 1;
                }
                $claim->where('test_job_scope', $job->test_job_scope);
                if (($scope['managed_destination'] ?? false) === true) {
                    if ($job->destination_password === null) {
                        $this->error('The queued test is missing its destination credential.');

                        return 1;
                    }
                    $password = Crypt::decryptString($job->destination_password);
                    $claim->where('destination_password', $job->destination_password);
                }
            }
            $limits = WorkerLimits::forRequest($job);
            $token = Crypt::decryptString($encrypted);
            $updated = $claim->where('google_token', $encrypted)->update([
                'status' => 'test_running',
                'queued_at' => $now,
                'updated_at' => $now,
                'google_state_hash' => null,
                'google_token' => $limits['renewable'] ? $encrypted : null,
                'google_token_expires_at' => $limits['renewable'] ? $job->google_token_expires_at : null,
                'destination_password' => null,
            ]);
            if ($updated === 1) {
                MigrationAttempt::record($attempt, $this->argument('id'), $limits);
                $this->line($token);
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
            $reason = $this->option('reason');
            if ($reason !== null && ($action !== 'failed' || TestFailure::tryFrom($reason) === null)) {
                $this->error('Invalid worker failure reason.');

                return 1;
            }

            $result = [
                'status' => 'test_'.$action,
                'test_failure_reason' => $reason ?? ($action === 'failed' ? TestFailure::Interrupted->value : null),
                'updated_at' => $now,
            ];
            $counts = [$this->option('copied'), $this->option('skipped'), $this->option('rerun-copied')];
            if ($counts !== [null, null, null]) {
                if (($action === 'succeeded' && $counts[2] !== '0')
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
            $updated = $live ? $request->where('active_attempt_id', $attempt)
                ->where('status', 'test_running')->update($result + GoogleCredentials::clear()) : 0;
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
            $this->error('Expected claim, claim-google, claim-queued-google, check, heartbeat, metadata, renew-token, succeeded, or failed.');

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
    });
})->purpose('Record a manual test worker transition');

Artisan::command('migrator:recover-tests', function (): void {
    $this->info('Recovered '.MigrationAttempt::recover().' interrupted attempt(s).');
})->purpose('Fail expired worker attempts without retrying mailbox copies');

Artisan::command('migrator:next-test', function (): void {
    GoogleCredentials::purgeExpired();
    MigrationAttempt::recover();
    $now = now();
    $cutoff = $now->copy()->addMinutes(5);
    $queued = DB::table('migration_requests')->where('google_oauth', true)
        ->where('start_policy', 'manual')->where('status', 'test_requested');
    (clone $queued)->where(fn ($invalid) => $invalid->where('expires_at', '<=', $now)
        ->orWhereNull('expected_source_email')->orWhereNull('google_authorized_email')
        ->orWhereColumn('expected_source_email', '!=', 'google_authorized_email')
        ->orWhere(fn ($credentials) => $credentials
            ->where(fn ($access) => $access->whereNull('google_token')->orWhereNull('google_token_expires_at')->orWhere('google_token_expires_at', '<=', $cutoff))
            ->where(fn ($refresh) => $refresh->whereNull('google_refresh_token')->orWhere('google_refresh_token_expires_at', '<=', $now))))
        ->update(GoogleCredentials::clear() + [
            'status' => 'awaiting_start', 'destination_password' => null, 'updated_at' => $now,
        ]);
    $id = GoogleCredentials::whereUsable($queued->where('expires_at', '>', $now))
        ->orderBy('queued_at')->value('id');
    if ($id !== null) {
        $this->line($id);
    }
})->purpose('Find the next explicitly requested manual Google test');

Artisan::command('migrator:test-scope {id}', function (): int {
    $job = DB::table('migration_requests')->where('id', $this->argument('id'))
        ->where('start_policy', 'manual')
        ->whereIn('status', ['awaiting_start', 'test_requested'])->where('expires_at', '>', now())
        ->first(['test_job_scope', 'expected_source_email', 'google_oauth']);
    if ($job === null) {
        $this->error('No eligible manual test request.');

        return 1;
    }

    $scope = TestJobScope::decode($job->test_job_scope);
    if (($job->google_oauth && ! SourceMailbox::valid($job->expected_source_email))
        || ($scope !== null && (! TestJobScope::approved($scope)
            || ! SourceMailbox::matches($job->expected_source_email, $scope['source'] ?? null)))) {
        $this->error('The configured mailbox or folder is no longer approved.');

        return 1;
    }

    $this->line(json_encode($scope, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Read the immutable scope of an eligible Google test request');

Artisan::command('migrator:test-source {id}', function (): int {
    $job = DB::table('migration_requests')->where('id', $this->argument('id'))
        ->where('start_policy', 'manual')->whereIn('status', ['awaiting_start', 'test_requested'])
        ->where('expires_at', '>', now())->first(['expected_source_email', 'google_oauth']);
    if ($job === null || ($job->google_oauth && ! SourceMailbox::valid($job->expected_source_email))) {
        $this->error('No eligible source mailbox for this request.');
        return 1;
    }
    $this->line($job->google_oauth ? $job->expected_source_email : 'null');
    return 0;
})->purpose('Read the verified source mailbox for the legacy direct runner');
