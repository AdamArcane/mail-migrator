<?php

namespace Tests;

use App\Support\GenericImapFolders;
use App\Support\ImapEndpoint;
use App\Support\MigrationAttempt;
use App\Support\SourceConnection;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class ImapSourceTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const FOLDERS = [['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost',
            'migrator.start_policy' => 'manual', 'migrator.preflight_required' => true,
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture']);
        Http::preventStrayRequests();
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->andReturn(self::FOLDERS)->byDefault();
    }

    private function invitation(): object
    {
        $invite = TestInvitation::issue('manual', true, 'Generic IMAP test');
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        return DB::table('migration_requests')->where('id', $invite['id'])->first();
    }

    private function begin(object $job): array
    {
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'imap'])->assertStatus(303)->assertRedirect('/migration/'.$job->id.'/imap');
        $this->get('/migration/'.$job->id.'/imap')->assertOk()->assertSee('Check and connect mailbox')->assertDontSee('target="_blank"', false);
        return ['connection_nonce' => session('imap_flow.nonce')];
    }

    private function details(): array
    {
        return ['source_host' => 'imap.example.com', 'source_port' => 993, 'source_security' => 'tls',
            'source_login' => 'CaseUser', 'source_password' => ' private fixture password '];
    }

    private function connect(): object
    {
        $job = $this->invitation();
        $this->post('/migration/'.$job->id.'/imap', $this->begin($job) + $this->details())->assertStatus(303);
        return DB::table('migration_requests')->where('id', $job->id)->first();
    }

    private function queue(object $job): string
    {
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('imap.example.com')->assertSee('CaseUser')->assertDontSee($this->details()['source_password']);
        $this->post('/operator/requests/'.$job->id.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($job->id, $job), 'destination' => 'new',
            'host' => 'mx.example.com', 'login' => 'destination', 'password' => 'destination-fixture', 'folders' => ['INBOX'],
        ], $this->signInOperator())->assertStatus(303);
        return DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
    }

    private function args(object $job, string $action, string $attempt, string $scope): array
    {
        return ['id' => $job->id, 'action' => $action, '--attempt' => $attempt, '--scope-hash' => hash('sha256', $scope)];
    }

    public function test_recipient_connects_non_email_username_without_queuing_copy_and_password_is_not_rendered(): void
    {
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->once()
            ->with('imap.example.com', 'CaseUser', ' private fixture password ', 993, 'tls')->andReturn(self::FOLDERS);
        $job = $this->connect();
        $this->assertSame('imap', $job->source_provider);
        $this->assertSame('awaiting_start', $job->status);
        $this->assertSame('CaseUser', $job->google_authorized_email);
        $this->assertNotSame($this->details()['source_password'], $job->imap_password);
        $this->assertSame($this->details()['source_password'], Crypt::decryptString($job->imap_password));
        $this->assertNull($job->google_token);
        $this->assertNull($job->google_refresh_token);
        $this->assertTrue(SourceConnection::usable($job));
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('IMAP mailbox connected')->assertSee('imap.example.com')
            ->assertDontSee($this->details()['source_password'])->assertDontSee($job->imap_password);
        $this->assertDatabaseMissing('migration_attempts', ['request_id' => $job->id]);
        Http::assertNothingSent();
    }

    public function test_imap_works_without_google_oauth_configuration(): void
    {
        config(['google-oauth.client_secret' => null]);
        $this->post('/operator/invites', ['name' => 'IMAP without Google'], $this->signInOperator())->assertStatus(303);
        $job = $this->connect();
        $this->assertTrue(SourceConnection::usable($job));
    }

    public function test_preflight_copy_and_terminal_cleanup_use_password_and_immutable_endpoint_scope(): void
    {
        $job = $this->connect();
        $scope = $this->queue($job);
        $decoded = json_decode($scope, true);
        $this->assertSame('imap', $decoded['source_provider']);
        $this->assertSame('imap.example.com', $decoded['source_host']);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt, $scope))->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt, $scope) + ['--phase' => 'preview'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt, $scope) + ['--total' => '2'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt, $scope))->assertExitCode(0);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertStatus(303);
        $copy = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', $copy, $scope))->assertExitCode(0);
        $limits = json_decode(DB::table('migration_attempts')->where('id', $copy)->value('limits'), true);
        $this->assertFalse($limits['renewable']);
        $this->assertSame(21600, $limits['max_seconds']);
        $this->artisan('migrator:imap-test', $this->args($job, 'succeeded', $copy, $scope) + ['--copied' => '2', '--skipped' => '0', '--rerun-copied' => '0'])->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_succeeded', 'imap_password' => null]);
    }

    public function test_password_is_not_flashed_after_bad_settings_and_starttls_requires_its_matching_port(): void
    {
        $job = $this->invitation();
        $this->post('/migration/'.$job->id.'/imap', $this->begin($job) + array_replace($this->details(), ['source_port' => 143]))
            ->assertSessionHasErrors('source_port')->assertSessionMissing('_old_input.source_password');
        $this->assertNull(DB::table('migration_requests')->where('id', $job->id)->value('imap_password'));
        $this->post('/migration/'.$job->id.'/imap', ['connection_nonce' => session('imap_flow.nonce')] + array_replace($this->details(), ['source_port' => 143, 'source_security' => 'starttls']))->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'imap_port' => 143, 'imap_security' => 'starttls']);
    }

    public function test_bad_login_is_sanitized_and_cannot_store_or_flash_credentials(): void
    {
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->andThrow(new \RuntimeException('PRIVATE SERVER TRANSCRIPT secret'));
        $job = $this->invitation();
        $this->post('/migration/'.$job->id.'/imap', $this->begin($job) + $this->details())
            ->assertSessionHasErrors('source_connection')->assertSessionMissing('_old_input.source_password');
        $this->get('/migration/'.$job->id.'/imap')->assertOk()->assertDontSee('PRIVATE SERVER TRANSCRIPT')->assertDontSee($this->details()['source_password']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization', 'imap_password' => null]);
        $this->assertDatabaseHas('source_connection_events', ['request_id' => $job->id, 'outcome' => 'failed', 'reason' => 'unknown']);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()
            ->assertSee('IMAP connection checks')->assertSee('could identify a safe reason')
            ->assertDontSee('PRIVATE SERVER TRANSCRIPT')->assertDontSee($this->details()['source_password']);
    }

    public function test_operator_sees_a_safe_reason_for_a_failed_connection_and_a_later_success(): void
    {
        $job = $this->invitation();
        $nonce = $this->begin($job);
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->once()
            ->andThrow(new \RuntimeException('IMAP login check failed.'));
        $this->post('/migration/'.$job->id.'/imap', $nonce + $this->details())
            ->assertSessionHasErrors('source_connection');
        $this->assertDatabaseHas('source_connection_events', [
            'request_id' => $job->id, 'host' => 'imap.example.com', 'port' => 993,
            'security' => 'tls', 'outcome' => 'failed', 'reason' => 'login_failed',
        ]);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()
            ->assertSee('The server did not complete the login check.')
            ->assertDontSee($this->details()['source_password']);
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->once()->andReturn(self::FOLDERS);
        $this->post('/migration/'.$job->id.'/imap', ['connection_nonce' => session('imap_flow.nonce')] + $this->details())
            ->assertStatus(303);
        $this->assertDatabaseHas('source_connection_events', ['request_id' => $job->id, 'outcome' => 'connected', 'reason' => null]);
    }

    public function test_another_recipient_and_replayed_connection_forms_cannot_replace_credentials(): void
    {
        $first = $this->invitation();
        $nonce = $this->begin($first);
        $this->invitation();
        $this->post('/migration/'.$first->id.'/imap', $nonce + $this->details())->assertNotFound();
        $job = $this->invitation();
        $nonce = $this->begin($job);
        $this->post('/migration/'.$job->id.'/imap', $nonce + $this->details())->assertStatus(303);
        $this->post('/migration/'.$job->id.'/imap', $nonce + $this->details())->assertStatus(419);
    }

    public function test_late_connection_check_cannot_overwrite_a_replacement_google_connection(): void
    {
        $job = $this->invitation();
        $nonce = $this->begin($job);
        $replacement = (string) Str::uuid();
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->andReturnUsing(function () use ($job, $replacement) {
            DB::table('migration_requests')->where('id', $job->id)->update(['source_provider' => 'google', 'imap_state_hash' => null,
                'google_connection_id' => $replacement, 'status' => 'awaiting_start', 'google_authorized_email' => 'other@example.com']);
            return self::FOLDERS;
        });
        $this->post('/migration/'.$job->id.'/imap', $nonce + $this->details())->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_connection_id' => $replacement, 'imap_password' => null]);
    }

    public function test_cancel_expiry_and_retries_preserve_the_correct_credential_lifecycle(): void
    {
        $job = $this->connect();
        $scope = $this->queue($job);
        $this->post('/operator/requests/'.$job->id.'/cancel', [], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancelled', 'imap_password' => null]);
        $job = $this->connect();
        DB::table('migration_requests')->where('id', $job->id)->update(['expires_at' => now()]);
        SourceConnection::purgeExpired();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'imap_password' => null]);
    }

    public function test_imap_retry_cannot_change_server_username_or_provider(): void
    {
        $job = $this->connect();
        $scope = $this->queue($job);
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_running']);
        $attempt = (string) Str::uuid();
        MigrationAttempt::record($attempt, $job->id);
        $this->artisan('migrator:imap-test', $this->args($job, 'failed', $attempt, $scope) + ['--reason' => 'copy_failed'])->assertExitCode(0);
        $this->assertNotNull(DB::table('migration_requests')->where('id', $job->id)->value('imap_password'));
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertConflict();
        $nonce = $this->begin($job);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('Reconnect your IMAP mailbox')->assertSee('value="imap"', false);
        $this->post('/migration/'.$job->id.'/imap', $nonce + array_replace($this->details(), ['source_host' => 'other.example.com', 'source_login' => 'OtherUser']))->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'imap_host' => 'imap.example.com', 'imap_login' => 'CaseUser']);
    }

    public function test_connection_checks_are_rate_limited_per_invitation(): void
    {
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->andThrow(new \RuntimeException('Denied'));
        $job = $this->invitation();
        $this->begin($job);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post('/migration/'.$job->id.'/imap', ['connection_nonce' => session('imap_flow.nonce')] + $this->details())->assertSessionHasErrors('source_connection');
        }
        $this->post('/migration/'.$job->id.'/imap', ['connection_nonce' => session('imap_flow.nonce')] + $this->details())->assertStatus(429);
        $this->assertNull(DB::table('migration_requests')->where('id', $job->id)->value('imap_password'));
    }

    public function test_mixed_dns_answers_are_rejected_even_when_the_first_address_is_public(): void
    {
        $endpoint = new class extends ImapEndpoint {
            protected function records(string $host): array { return [['ip' => '8.8.8.8'], ['ip' => '127.0.0.1']]; }
        };
        $this->expectException(\RuntimeException::class);
        $endpoint->resolve('imap.example.com');
    }

    public function test_google_copy_cannot_switch_to_imap_even_with_a_matching_email_login(): void
    {
        $job = $this->invitation();
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_running',
            'google_connection_id' => (string) Str::uuid(), 'expected_source_email' => 'source@example.com',
            'google_authorized_email' => 'source@example.com', 'google_token' => Crypt::encryptString('retained-access'),
            'google_token_expires_at' => now()->addHour(), 'test_job_scope' => json_encode([
                'source' => 'source@example.com', 'destination' => 'destination', 'destination_host' => 'mx.example.com',
                'managed_destination' => true, 'folders' => ['INBOX']])]);
        MigrationAttempt::record((string) Str::uuid(), $job->id);
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_failed']);
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'imap'])->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'source_provider' => 'google']);
    }

    public function test_source_cannot_be_approved_as_its_own_destination(): void
    {
        $job = $this->connect();
        $this->post('/operator/requests/'.$job->id.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($job->id, $job), 'destination' => 'new',
            'host' => 'imap.example.com', 'login' => 'CaseUser', 'password' => 'fixture', 'folders' => ['INBOX'],
        ], $this->signInOperator())->assertSessionHasErrors('destination');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'test_job_scope' => null]);
    }

    public function test_internal_reserved_and_shared_addresses_are_rejected(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1',
            '198.18.0.1', '192.0.2.1', '203.0.113.1', '224.0.0.1', '255.255.255.255', '0.0.0.0', '::1'] as $ip) {
            $this->assertFalse(ImapEndpoint::publicAddress($ip), $ip);
        }
        $this->assertTrue(ImapEndpoint::publicAddress('8.8.8.8'));
        $this->assertTrue(ImapEndpoint::publicAddress('1.1.1.1'));
    }

    public function test_install_presets_appear_on_invitations_and_seeding_preserves_admin_edits(): void
    {
        $job = $this->invitation();
        $this->get('/migration/'.$job->id)->assertSee('AOL Mail')->assertSee('Apple iCloud Mail')
            ->assertSee('Fastmail')->assertSee('Yahoo Mail')->assertSee('Other email (IMAP)');

        DB::table('imap_source_profiles')->where('name', 'Fastmail')->update(['name' => 'Our Fastmail', 'enabled' => false]);
        $migration = require database_path('migrations/2026_11_08_000008_seed_imap_source_profiles.php');
        $migration->up();

        $this->assertDatabaseMissing('imap_source_profiles', ['name' => 'Fastmail']);
        $this->assertDatabaseHas('imap_source_profiles', ['name' => 'Our Fastmail', 'host' => 'imap.fastmail.com', 'enabled' => false]);
        $this->get('/migration/'.$job->id)->assertDontSee('Our Fastmail');
    }

    public function test_custom_profile_pins_server_for_connection_and_retry_after_edit_and_disable(): void
    {
        $settings = '/operator/settings/source-providers';
        $this->signInOperator();
        $created = $this->post($settings.'/imap', ['name' => 'Company Mail', 'host' => 'IMAP.example.com', 'security' => 'tls', 'enabled' => 1])
            ->assertStatus(303);
        $profile = DB::table('imap_source_profiles')->where('name', 'Company Mail')->first();
        $created->assertRedirect($settings.'/imap/'.$profile->id.'/edit');
        $this->get($settings.'/imap/'.$profile->id.'/edit')->assertSee('Recipient connection instructions');
        $this->get($settings)->assertOk()->assertSee('aria-label="Source providers"', false)->assertSee('Company Mail')->assertDontSee('name="oauth_client_secret"', false)
            ->assertSee('Google')->assertSee('Microsoft 365')->assertSee('Other email (IMAP)');
        $this->get($settings.'/imap/new')->assertOk()->assertSee('Add custom IMAP provider');
        $this->get($settings.'/imap/'.$profile->id.'/edit')->assertOk()->assertSee('Edit Company Mail')->assertSee('imap.example.com');
        $job = $this->invitation();
        $this->get('/migration/'.$job->id)->assertSee('Company Mail')->assertSee('Other email (IMAP)');
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'imap-'.$profile->id])->assertStatus(303);
        $this->get('/migration/'.$job->id.'/imap')->assertOk()->assertSee('Connect your Company Mail mailbox')
            ->assertDontSee('name="source_host"', false)->assertDontSee('name="source_port"', false)->assertDontSee('name="source_security"', false)
            ->assertSee('name="source_login"', false)->assertSee('name="source_password"', false);
        $nonce = session('imap_flow.nonce');

        $this->post($settings.'/imap/'.$profile->id, ['name' => 'Company Mail', 'host' => 'replacement.example.com', 'security' => 'starttls', 'enabled' => 0])
            ->assertRedirect($settings);
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->twice()
            ->with('imap.example.com', 'CaseUser', ' private fixture password ', 993, 'tls')->andReturn(self::FOLDERS);
        $this->post('/migration/'.$job->id.'/imap', ['connection_nonce' => $nonce] + array_replace($this->details(), ['source_host' => 'injected.example.com']))
            ->assertStatus(303);
        $job = DB::table('migration_requests')->find($job->id);
        $this->assertSame($profile->id, $job->imap_profile_id);
        $this->assertSame('imap.example.com', $job->imap_host);
        $scope = $this->queue($job);
        $this->assertSame($profile->id, json_decode($scope, true)['source_profile_id']);
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_running']);
        $attempt = (string) Str::uuid();
        MigrationAttempt::record($attempt, $job->id);
        $this->artisan('migrator:imap-test', $this->args($job, 'failed', $attempt, $scope) + ['--reason' => 'copy_failed'])->assertSuccessful();
        $this->post('/migration/'.$job->id.'/imap', $this->begin($job) + array_replace($this->details(), ['source_login' => 'OtherUser']))
            ->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'imap_profile_id' => $profile->id, 'imap_host' => 'imap.example.com', 'imap_login' => 'CaseUser']);

        $fresh = $this->invitation();
        $this->get('/migration/'.$fresh->id)->assertDontSee('Company Mail')->assertSee('Other email (IMAP)');
        $this->post('/migration/'.$fresh->id.'/authorize', ['provider' => 'imap-'.$profile->id])->assertSessionHasErrors('provider');
    }

    public function test_custom_profile_management_requires_admin_and_rejects_invalid_endpoints(): void
    {
        $settings = '/operator/settings/source-providers';
        $input = ['name' => 'Company Mail', 'host' => 'imap.example.com', 'security' => 'tls', 'enabled' => 1];
        $this->get($settings)->assertRedirect('/operator/login');
        $this->signInOperator('operator');
        $this->get($settings)->assertForbidden();
        $this->get($settings.'/imap/new')->assertForbidden();
        $this->post($settings.'/imap', $input)->assertForbidden();
        $this->signInOperator();
        $this->post($settings.'/imap', array_replace($input, ['host' => '127.0.0.1']))->assertSessionHasErrors('host', null, 'imapCreate');
        $this->post($settings.'/imap', array_replace($input, ['security' => 'plain']))->assertSessionHasErrors('security', null, 'imapCreate');
        $this->assertDatabaseMissing('imap_source_profiles', ['name' => 'Company Mail']);
    }

}
