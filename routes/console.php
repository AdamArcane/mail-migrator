<?php

use App\Http\GoogleConsentController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Support\TestFailure;
use App\Support\TestInvitation;
use App\Support\TestJobScope;

Artisan::command('migrator:invite {--google}', function (): int {
    $policy = config('migrator.start_policy');

    if (! in_array($policy, ['manual', 'automatic'], true)) {
        $this->error('MIGRATOR_START_POLICY must be manual or automatic.');

        return 1;
    }

    $google = $this->option('google');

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
        ->update([
            'expires_at' => $now,
            'operator_invitation_token' => null,
            'google_state_hash' => null,
            'google_token' => null,
            'google_token_expires_at' => null,
            'updated_at' => $now,
        ]);

    if ($updated !== 1) {
        $this->error('No active invitation matches that request.');

        return 1;
    }

    $this->info('Invitation and associated status access revoked.');

    return 0;
})->purpose('Revoke a test invitation and status access');

Artisan::command('migrator:imap-test {id} {action} {--copied=} {--skipped=} {--rerun-copied=} {--reason=} {--scope-hash=}', function (): int {
    $now = now();
    $request = DB::table('migration_requests')
        ->where('id', $this->argument('id'))
        ->where('start_policy', 'manual');
    $action = $this->argument('action');

    if (in_array($action, ['claim-google', 'claim-queued-google'], true)) {
        $claim = $request->where('google_oauth', true)
            ->where('status', $action === 'claim-google' ? 'awaiting_start' : 'test_requested')->where('expires_at', '>', $now)
            ->where('google_token_expires_at', '>', $now->copy()->addMinutes(5));
        if ($action === 'claim-google') {
            // The direct runner is reserved for legacy CLI invitations.
            $claim->whereNull('operator_invitation_token')->whereNull('test_job_scope');
        }
        $job = $claim->first(['google_token', 'test_job_scope']);
        $encrypted = $job->google_token ?? null;
        if ($encrypted === null) {
            $this->error('An eligible Google test request needs fresh browser consent.');

            return 1;
        }

        if ($action === 'claim-queued-google') {
            $scope = TestJobScope::decode($job->test_job_scope);
            $expected = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
            if (! hash_equals($expected, (string) $this->option('scope-hash'))
                || ($scope !== null && ! TestJobScope::approved($scope))) {
                $this->error('The queued test scope changed or is no longer approved.');

                return 1;
            }
            $claim->where('test_job_scope', $job->test_job_scope);
        }
        $token = Crypt::decryptString($encrypted);
        $updated = $claim->where('google_token', $encrypted)->update([
            'status' => 'test_running',
            'queued_at' => $now,
            'updated_at' => $now,
            'google_state_hash' => null,
            'google_token' => null,
            'google_token_expires_at' => null,
        ]);
        if ($updated === 1) {
            $this->line($token);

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

        $updated = $request->where('status', 'test_running')->update($result);
    } else {
        $this->error('Expected claim, claim-google, succeeded, or failed.');

        return 1;
    }

    if ($updated !== 1) {
        $this->error('The request is ineligible for this test worker transition.');

        return 1;
    }

    return 0;
})->purpose('Record a manual test worker transition');

Artisan::command('migrator:next-test', function (): void {
    $cutoff = now()->addMinutes(5);
    $queued = DB::table('migration_requests')->where('google_oauth', true)
        ->where('start_policy', 'manual')->where('status', 'test_requested')
        ->where('expires_at', '>', now());
    (clone $queued)->where('google_token_expires_at', '<=', $cutoff)->update([
        'status' => 'awaiting_start', 'google_token' => null, 'google_token_expires_at' => null, 'updated_at' => now(),
    ]);
    $id = $queued->where('google_token_expires_at', '>', $cutoff)->orderBy('queued_at')->value('id');
    if ($id !== null) {
        $this->line($id);
    }
})->purpose('Find the next explicitly requested manual Google test');

Artisan::command('migrator:test-scope {id}', function (): int {
    $job = DB::table('migration_requests')->where('id', $this->argument('id'))
        ->where('start_policy', 'manual')
        ->whereIn('status', ['awaiting_start', 'test_requested'])->where('expires_at', '>', now())
        ->first(['test_job_scope']);
    if ($job === null) {
        $this->error('No eligible manual test request.');

        return 1;
    }

    $scope = TestJobScope::decode($job->test_job_scope);
    if ($scope !== null && ! TestJobScope::approved($scope)) {
        $this->error('The configured mailbox or folder is no longer approved.');

        return 1;
    }

    $this->line(json_encode($scope, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Read the immutable scope of an eligible Google test request');
