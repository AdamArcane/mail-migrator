<?php

namespace Tests;

use App\Support\MigrationAttempt;
use App\Support\MailboxConnection;
use App\Support\MigrationFollowUpSettings;
use App\Support\MigrationMonitoring;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MigrationMonitoringTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private function completeCopy(?int $monitoringHours = 1): object
    {
        $this->freezeSecond();
        $id = TestInvitation::issue('manual', true)['id'];
        $scope = [
            'source' => 'source@example.com', 'source_provider' => 'imap', 'source_host' => 'imap.example.com',
            'source_port' => 993, 'source_security' => 'tls', 'destination' => 'dest@example.com',
            'destination_host' => 'mx.example.com', 'managed_destination' => true, 'folders' => ['INBOX'],
        ];
        DB::table('migration_requests')->where('id', $id)->update([
            'status' => 'test_requested', 'source_provider' => 'imap',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_security' => 'tls',
            'imap_login' => 'source@example.com', 'expected_source_email' => 'source@example.com',
            'google_authorized_email' => 'source@example.com', 'google_connection_id' => (string) Str::uuid(),
            'imap_password' => Crypt::encryptString('source-fixture'),
            'destination_password' => Crypt::encryptString('destination-fixture'),
            'monitoring_hours' => $monitoringHours, 'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
            'expires_at' => now()->addMinutes(5),
        ]);
        $copy = (string) Str::uuid();
        $this->worker($id, $copy, 'claim-queued-google', ['--scope-hash' => hash('sha256', json_encode($scope))]);
        $this->worker($id, $copy, 'succeeded', ['--copied' => '4', '--skipped' => '0', '--rerun-copied' => '1']);
        $job = $this->job($id);
        $this->assertSame('test_succeeded', $job->status);
        $this->assertSame($monitoringHours === null ? null : 'active', $job->monitoring_status);
        $this->assertSame($monitoringHours === null ? null : now()->toDateTimeString(), $job->monitoring_due_at);
        $this->assertSame(1, $job->test_rerun_copied);
        $this->assertSame($copy, $job->active_attempt_id);

        return $job;
    }

    private function worker(string $id, string $attempt, string $action, array $arguments = [], int $exit = 0): void
    {
        $this->artisan('migrator:imap-test', ['id' => $id, 'action' => $action, '--attempt' => $attempt] + $arguments)
            ->assertExitCode($exit);
    }

    private function job(string $id): object
    {
        return DB::table('migration_requests')->where('id', $id)->first();
    }

    private function claim(object $job, int $exit = 0): string
    {
        $attempt = (string) Str::uuid();
        $scope = json_encode(MigrationMonitoring::scope($job), JSON_THROW_ON_ERROR);
        if ($exit === 0) {
            $this->artisan('migrator:test-scope', ['id' => $job->id, '--monitor' => true])
                ->expectsOutput($scope)->assertExitCode(0);
        }
        $this->worker($job->id, $attempt, 'claim-monitor', [
            '--scope-hash' => hash('sha256', $scope),
        ], $exit);

        return $attempt;
    }

    private function settings(array $values): array
    {
        return $values + MigrationFollowUpSettings::get();
    }

    public function test_monitoring_login_failure_shows_the_server_and_recovers_through_preflight(): void
    {
        $job = $this->completeCopy();
        $path = '/operator/requests/'.$job->id;
        $headers = $this->signInOperator();
        $this->post($path.'/follow-up/recover', [], $headers)->assertConflict();
        $attempt = $this->claim($job);
        $this->worker($job->id, $attempt, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $attempt, 'failed', ['--phase' => 'copy', '--transfer-exit' => '162']);

        $this->assertDatabaseHas('migration_attempts', ['id' => $attempt, 'failure_reason' => 'destination_imap_auth_failed']);
        $this->get($path)->assertOk()
            ->assertSeeInOrder(['Monitoring needs attention', 'The destination IMAP server refused the mailbox login.',
                'mx.example.com', 'Recover follow-up', 'Initial transfer complete'])
            ->assertDontSee('destination-fixture');

        $this->post($path.'/follow-up/recover', [], $headers)->assertRedirect($path);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'succeeded', 'copied' => 4]);
        $this->get($path)->assertOk()->assertSee('Reconnect source mailbox');

        DB::table('migration_requests')->where('id', $job->id)->update(['imap_password' => Crypt::encryptString('source-fixture')]);
        \App\Support\MigrationDestination::save('mx.example.com', 'dest@example.com', Crypt::encryptString('rejected-saved-password'));
        $this->get($path)->assertOk()->assertSee('Destination password')->assertSee('Run preflight only');
        $this->post($path.'/retry', ['password' => 'new-destination-fixture'], $headers)->assertRedirect($path);
        $this->assertSame('preflight_requested', $this->job($job->id)->status);
        $this->assertSame($job->test_job_scope, $this->job($job->id)->test_job_scope);
    }

    public function test_monitoring_source_and_historical_login_failures_are_distinguished(): void
    {
        $job = $this->completeCopy();
        $path = '/operator/requests/'.$job->id;
        $attempt = $this->claim($job);
        $this->worker($job->id, $attempt, 'failed', ['--phase' => 'copy', '--transfer-exit' => '161']);
        $this->assertDatabaseHas('migration_attempts', ['id' => $attempt, 'failure_reason' => 'source_imap_auth_failed']);
        $this->get($path, $this->signInOperator())->assertOk()
            ->assertSee('The source IMAP server refused the mailbox login.')
            ->assertSee('<strong>Source</strong> imap.example.com', false);

        DB::table('migration_requests')->where('id', $job->id)->update(['monitoring_failure' => 'imap_authentication_failed']);
        $this->get($path)->assertOk()->assertSee('The worker did not identify which server.')
            ->assertSee('<strong>Source</strong> imap.example.com', false)
            ->assertSee('<strong>Destination</strong> mx.example.com', false);
    }

    public function test_admin_can_set_follow_up_policy_and_operator_cannot_change_it(): void
    {
        $path = '/operator/settings/migration-follow-up';
        $input = $this->settings(['retention_hours' => 3, 'max_monitoring_hours' => 24, 'default_monitoring_hours' => 12]);
        $this->post($path, $input, $this->signInOperator('operator'))->assertForbidden();
        $this->get($path, $this->signInOperator())->assertOk()->assertSee('Retain mailbox access after completion');
        $this->post($path, $input, $this->signInOperator())->assertStatus(303);
        $this->assertSame(3, MigrationFollowUpSettings::get()['retention_hours']);
        $this->post($path, ['default_monitoring_hours' => 25] + $input, $this->signInOperator())
            ->assertSessionHasErrors('default_monitoring_hours');
    }

    public function test_completed_migration_can_rerun_once_then_start_monitoring_with_retained_access(): void
    {
        DB::table('migration_follow_up_settings')->insert(['id' => 1] + $this->settings([
            'retention_hours' => 2, 'interval_minutes' => 7, 'pass_runtime_minutes' => 12,
        ]));
        $job = $this->completeCopy(null);
        $deadline = now()->addHours(2)->toDateTimeString();
        $this->assertSame($deadline, $job->credentials_retained_until);
        $this->assertNotNull($job->destination_password);
        $path = '/operator/requests/'.$job->id;
        $menuLink = $path.'/monitoring/start';
        $this->get($path, $this->signInOperator())->assertOk()
            ->assertSeeInOrder(['Migration actions for', $menuLink, 'Rerun migration', 'Mailbox access is retained until'], false);
        $this->get($menuLink)->assertRedirect($path.'#follow-up-hours');
        $this->get($menuLink.'?modal=1')->assertOk()->assertSee('Monitoring duration (hours)')
            ->assertSee('value="48"', false)->assertSee('max="168"', false)->assertDontSee('destination-fixture');

        $this->travel(6)->minutes();
        $this->get('/operator?status=complete')->assertOk()->assertSee($menuLink, false)->assertSee('Rerun migration');
        $this->from('/operator')->post($path.'/follow-up', ['follow_up' => 'monitor', 'monitoring_hours' => 169])
            ->assertRedirect($path.'#follow-up-hours')->assertSessionHasErrors('monitoring_hours');
        $this->post($path.'/follow-up', ['follow_up' => 'rerun'], $this->signInOperator())->assertStatus(303);
        $this->post($path.'/follow-up', ['follow_up' => 'monitor', 'monitoring_hours' => 1], $this->signInOperator())->assertConflict();
        $this->get('/operator')->assertOk()->assertDontSee($menuLink, false)->assertDontSee('Rerun migration');
        $this->get($menuLink.'?modal=1')->assertConflict();
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $rerun = $this->claim($job);
        $this->assertDatabaseHas('migration_attempts', ['id' => $rerun, 'kind' => 'monitor_manual']);
        $this->worker($job->id, $rerun, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $rerun, 'succeeded', ['--copied' => '3']);
        $this->claim($job, 1);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'test_succeeded', 'monitoring_status' => 'rerun_complete',
            'credentials_retained_until' => $deadline, 'monitoring_copied' => 3, 'active_attempt_id' => $job->active_attempt_id,
        ]);

        $this->post($path.'/follow-up', ['follow_up' => 'monitor', 'monitoring_hours' => 1], $this->signInOperator())->assertStatus(303);
        $attempt = $this->claim($job);
        $this->assertSame(now()->addMinutes(12)->toDateTimeString(),
            DB::table('migration_attempts')->where('id', $attempt)->value('hard_deadline_at'));
        $this->worker($job->id, $attempt, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $attempt, 'succeeded', ['--copied' => '1']);
        $this->assertSame(now()->addMinutes(7)->toDateTimeString(), $this->job($job->id)->monitoring_due_at);
        $this->post($path.'/monitoring/stop', [], $this->signInOperator())->assertStatus(303);
        $this->assertSame($deadline, $this->job($job->id)->credentials_retained_until);
        $this->travel(2)->hours();
        $this->get('/operator')->assertOk()->assertDontSee($menuLink, false)->assertDontSee('Rerun migration');
        $this->get($path)->assertOk()->assertDontSee($menuLink, false)->assertDontSee('Rerun migration');
        $this->post($path.'/follow-up', ['follow_up' => 'rerun'], $this->signInOperator())->assertConflict();
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'credentials_retained_until' => null, 'imap_password' => null, 'destination_password' => null,
        ]);
    }

    public function test_list_and_detail_show_follow_up_status_and_stop_action(): void
    {
        $job = $this->completeCopy();
        $path = '/operator/requests/'.$job->id;
        $stopPath = $path.'/monitoring/stop';
        $this->signInOperator();

        $this->get('/operator?status=active')->assertOk()->assertSee('Initial catch-up pending')->assertSee($stopPath, false);
        $this->get('/operator?status=complete')->assertOk()->assertDontSee($path, false);
        $this->get($path)->assertOk()->assertSeeInOrder(['Migration actions for', $stopPath, 'Initial catch-up pending'], false);

        $attempt = $this->claim($job);
        $this->get('/operator')->assertOk()->assertSee('Copying new mail');
        $this->worker($job->id, $attempt, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $attempt, 'succeeded', ['--copied' => '2']);
        $this->get('/operator')->assertOk()->assertSee('Monitoring for new mail');

        $this->travel(1)->hour();
        $this->get('/operator?status=active')->assertOk()->assertSee('Final check pending');
        $attempt = $this->claim($job);
        $this->get('/operator')->assertOk()->assertSee('Final check running')->assertSee($stopPath, false);
        $this->worker($job->id, $attempt, 'failed', ['--reason' => 'copy_failed']);
        $this->get('/operator?status=attention')->assertOk()
            ->assertSee('Monitoring expired · final check incomplete')->assertDontSee($stopPath, false);
    }

    public function test_immediate_and_final_passes_keep_the_original_result_and_release_credentials(): void
    {
        $job = $this->completeCopy();
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $this->artisan('migrator:queued-mode', ['id' => $job->id])->expectsOutput('monitor')->assertExitCode(0);
        $immediate = $this->claim($job);
        $this->claim($job, 1);
        $this->worker($job->id, $immediate, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $immediate, 'succeeded', ['--copied' => '2']);
        $this->assertSame(now()->addMinutes(15)->toDateTimeString(), $this->job($job->id)->monitoring_due_at);
        $this->claim($job, 1);

        $this->travel(1)->hour();
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $final = $this->claim($job);
        $this->assertDatabaseHas('migration_attempts', ['id' => $final, 'kind' => 'monitor_final']);
        $this->worker($job->id, $final, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $final, 'succeeded', ['--copied' => '1']);
        $this->claim($job, 1);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'test_succeeded', 'active_attempt_id' => $job->active_attempt_id,
            'monitoring_status' => 'expired', 'monitoring_copied' => 3, 'monitoring_attempt_id' => null,
            'monitoring_due_at' => null, 'imap_password' => null, 'destination_password' => null,
        ]);
    }

    public function test_oauth_source_can_renew_during_a_final_pass_after_the_invitation_expires(): void
    {
        $this->freezeSecond();
        $id = TestInvitation::issue('manual', true)['id'];
        $scope = ['source' => 'source@example.com', 'destination' => 'dest@example.com',
            'destination_host' => 'mx.example.com', 'managed_destination' => true, 'folders' => ['INBOX']];
        $source = MailboxConnection::create([
            'provider' => 'google', 'host' => 'imap.gmail.com', 'login' => $scope['source'], 'security' => 'tls',
            'google_token' => Crypt::encryptString('fixture-access'), 'google_token_expires_at' => now()->addHours(2),
            'google_refresh_token' => Crypt::encryptString('fixture-refresh'),
        ]);
        DB::table('migration_requests')->where('id', $id)->update([
            'status' => 'test_requested', 'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
            'expected_source_email' => $scope['source'], 'google_authorized_email' => $scope['source'],
            'google_connection_id' => (string) Str::uuid(), 'source_mailbox_id' => $source->id, 'operator_source' => true,
            'destination_password' => Crypt::encryptString('destination-fixture'),
            'expires_at' => now()->addMinutes(5), 'monitoring_hours' => 1,
        ]);
        $copy = (string) Str::uuid();
        $this->worker($id, $copy, 'claim-queued-google', ['--scope-hash' => hash('sha256', json_encode($scope))]);
        $this->worker($id, $copy, 'succeeded', ['--copied' => '0', '--skipped' => '0', '--rerun-copied' => '0']);

        $this->travel(1)->hour();
        $rotated = Crypt::encryptString('fixture-rotated-access');
        DB::table('mailbox_connections')->where('id', $source->id)->update(['google_token' => $rotated]);
        $this->artisan('migrator:next-test')->expectsOutput($id)->assertExitCode(0);
        $attempt = $this->claim($this->job($id));
        $this->assertSame($rotated, $this->job($id)->google_token);
        $this->worker($id, $attempt, 'renew-token');
        $this->worker($id, $attempt, 'failed', ['--reason' => 'copy_failed']);
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'test_succeeded',
            'monitoring_status' => 'expired_incomplete', 'monitoring_failure' => 'copy_failed', 'google_refresh_token' => null]);
    }

    public function test_stop_finishes_the_current_pass_and_suppresses_the_final_pass(): void
    {
        $job = $this->completeCopy();
        $attempt = $this->claim($job);
        $path = '/operator/requests/'.$job->id;
        $this->get($path, $this->signInOperator())->assertOk()->assertSee('Stop monitoring');
        $this->post($path.'/monitoring/stop', [], $this->signInOperator())->assertStatus(303);
        $this->assertSame('stopping', $this->job($job->id)->monitoring_status);
        $this->assertTrue(MigrationAttempt::live($attempt, $job->id)->exists());
        $this->worker($job->id, $attempt, 'heartbeat', ['--phase' => 'copy']);
        $this->worker($job->id, $attempt, 'succeeded', ['--copied' => '2']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'monitoring_status' => 'stopped',
            'monitoring_copied' => 2, 'imap_password' => null, 'destination_password' => null]);
        $this->travel(1)->hour();
        $this->claim($job, 1);
    }

    public function test_stop_suppresses_an_unclaimed_pass(): void
    {
        $job = $this->completeCopy();
        $this->post('/operator/requests/'.$job->id.'/monitoring/stop', [], $this->signInOperator())->assertStatus(303);
        $this->claim($job, 1);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'monitoring_status' => 'stopped',
            'monitoring_attempt_id' => null, 'imap_password' => null, 'destination_password' => null]);
    }

    public function test_missed_final_check_expires_incomplete_without_starting_a_copy(): void
    {
        $job = $this->completeCopy();
        $this->travel(2)->hours();
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->claim($job, 1);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_succeeded',
            'monitoring_status' => 'expired_incomplete', 'monitoring_failure' => 'deadline',
            'imap_password' => null, 'destination_password' => null]);
    }

    public function test_lost_final_worker_is_recovered_without_retrying_the_copy(): void
    {
        $job = $this->completeCopy();
        $this->travel(1)->hour();
        $attempt = $this->claim($job);
        $this->travel(4)->minutes();
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->claim($job, 1);
        $this->assertDatabaseHas('migration_attempts', ['id' => $attempt, 'status' => 'failed', 'failure_reason' => 'interrupted']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_succeeded',
            'monitoring_status' => 'expired_incomplete', 'imap_password' => null, 'destination_password' => null]);
    }
}
