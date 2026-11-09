<?php

namespace Tests;

use App\Support\EmailAlerts;
use App\Support\MigrationAttempt;
use App\Support\NotificationMailer;
use App\Support\NotificationSettings;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Mockery;

final class NotificationSettingsTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const PATH = '/operator/settings/notifications';

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function settings(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => '1', 'host' => 'smtp.example.com', 'port' => '587', 'encryption' => 'starttls',
            'username' => 'mailer@example.com', 'smtp_password' => ' fixture password <&> ',
            'from_address' => 'alerts@example.com', 'from_name' => 'Migration alerts',
            'recipients' => "first@example.com\n second@example.com,first@example.com",
            'migration_failures' => '1', 'operational_failures' => '1',
        ];
    }

    private function save(array $overrides = []): void
    {
        $this->post(self::PATH, $this->settings($overrides), $this->signInOperator())->assertStatus(303);
    }

    public function test_admin_settings_and_mutations_require_the_operator_identity(): void
    {
        foreach (['/operator/settings', self::PATH] as $path) {
            $this->guestOperator()->get($path)->assertRedirect('/operator/login');
            $this->guestOperator()->get($path, ['Tailscale-User-Login' => 'other@example.com'])->assertRedirect('/operator/login');
        }
        $this->guestOperator()->post(self::PATH, $this->settings())->assertRedirect('/operator/login');
        $this->guestOperator()->post(self::PATH.'/test')->assertRedirect('/operator/login');
        $this->assertDatabaseCount('notification_settings', 0);
        $this->get('/operator/settings', $this->signInOperator())->assertOk()->assertSee('Email notifications')->assertSee('Settings categories');
        $this->get(self::PATH, $this->signInOperator())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_saved_password_is_encrypted_hidden_preserved_and_bound_to_connection(): void
    {
        $this->save();
        $settings = NotificationSettings::get();
        $this->assertNotSame($this->settings()['smtp_password'], $settings['smtp_password']);
        $this->assertSame($this->settings()['smtp_password'], Crypt::decryptString($settings['smtp_password']));
        $this->assertSame(['first@example.com', 'second@example.com'], $settings['recipients']);
        $this->get(self::PATH, $this->signInOperator())->assertOk()->assertSee('A password is saved')
            ->assertDontSee($this->settings()['smtp_password'])->assertDontSee($settings['smtp_password']);
        $this->save(['smtp_password' => '']);
        $this->assertSame($settings['smtp_password'], NotificationSettings::get()['smtp_password']);
        $this->post(self::PATH, $this->settings(['host' => 'other.example.com', 'smtp_password' => '']), $this->signInOperator())
            ->assertSessionHasErrors('smtp_password');
        $this->assertSame('smtp.example.com', NotificationSettings::get()['host']);
        $this->save(['username' => '', 'smtp_password' => '', 'clear_password' => '1']);
        $this->assertNull(NotificationSettings::get()['smtp_password']);
    }

    public function test_invalid_settings_never_flash_smtp_password_or_allow_header_injection(): void
    {
        $this->post(self::PATH, $this->settings(['port' => '0', 'from_name' => "Name\r\nBcc: leak@example.com"]), $this->signInOperator())
            ->assertSessionHasErrors(['port', 'from_name'])->assertSessionMissing('_old_input.smtp_password');
        $this->assertDatabaseCount('notification_settings', 0);
        $this->post(self::PATH, $this->settings(['recipients' => 'not-an-email']), $this->signInOperator())
            ->assertSessionHasErrors('recipient_list.0')->assertSessionMissing('_old_input.smtp_password');
        $this->post(self::PATH, $this->settings(['host' => 'https://smtp.example.com']), $this->signInOperator())->assertSessionHasErrors('host');
        $this->post(self::PATH, $this->settings(['migration_failures' => '0', 'operational_failures' => '0']), $this->signInOperator())
            ->assertSessionHasErrors('enabled');
    }

    public function test_test_email_uses_saved_settings_while_disabled_and_is_rate_limited(): void
    {
        $this->save(['enabled' => '0']);
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->once()->withArgs(fn ($settings, $subject, $body, $id) =>
            $settings['recipients'] === ['first@example.com', 'second@example.com']
            && $subject === 'Mail migrator test notification' && ! str_contains($body, 'password'));
        $this->app->instance(NotificationMailer::class, $mailer);
        $this->post(self::PATH.'/test', [], $this->signInOperator())->assertStatus(303)->assertSessionHas('operator_notice');
        $this->assertDatabaseHas('notification_events', ['category' => 'test', 'status' => 'sent', 'attempts' => 1]);
        $this->post(self::PATH.'/test', [], $this->signInOperator())->assertSessionHasErrors('test');
        $this->assertDatabaseCount('notification_events', 1);
    }

    public function test_delivery_failure_is_sanitized_and_not_stored_as_a_transcript(): void
    {
        $this->save();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->once()->andThrow(new \RuntimeException('Raw SMTP secret: fixture-password'));
        $this->app->instance(NotificationMailer::class, $mailer);
        $this->post(self::PATH.'/test', [], $this->signInOperator())->assertSessionHasErrors('test');
        $this->get(self::PATH, $this->signInOperator())->assertOk()->assertSee('Delivery failed')->assertDontSee('fixture-password');
        $event = DB::table('notification_events')->first();
        $this->assertSame('failed', $event->status);
        $this->assertNull($event->next_attempt_at);
        $this->assertStringNotContainsString('fixture-password', json_encode($event));
    }

    private function failedAttempt(string $finishedAt): string
    {
        $request = TestInvitation::issue('manual', true, 'Fixture migration');
        $attempt = (string) \Illuminate\Support\Str::uuid();
        MigrationAttempt::record($attempt, $request['id']);
        DB::table('migration_requests')->where('id', $request['id'])->update(['status' => 'test_failed']);
        DB::table('migration_attempts')->where('id', $attempt)->update([
            'status' => 'failed', 'finished_at' => $finishedAt, 'failure_reason' => 'copy_failed',
        ]);
        return $attempt;
    }

    public function test_only_new_failures_are_emailed_once_with_no_invitation_or_mailbox_secrets(): void
    {
        $this->failedAttempt((string) now()->subDay());
        $this->save();
        $attempt = $this->failedAttempt((string) now());
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->once()->withArgs(fn ($settings, $subject, $body, $id) =>
            $subject === 'Migration needs review' && str_contains($body, '/operator/requests/')
            && ! str_contains($body, '/invite/') && ! str_contains($body, $this->settings()['smtp_password']));
        $alerts = new EmailAlerts($mailer);
        $alerts->scan();
        $alerts->scan();
        $this->assertDatabaseCount('notification_events', 1);
        $this->assertDatabaseHas('notification_events', ['event_key' => 'migration:'.$attempt]);
        $this->assertSame(1, $alerts->deliver());
        $this->assertSame(0, $alerts->deliver());
    }

    public function test_operational_incidents_are_deduplicated_until_resolved(): void
    {
        $this->save();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->twice();
        $alerts = new EmailAlerts($mailer);
        $alerts->scan(['dispatcher_failed' => true]);
        $alerts->scan(['dispatcher_failed' => true]);
        $this->assertDatabaseCount('notification_events', 1);
        $this->assertSame(1, $alerts->deliver());
        $alerts->scan(['dispatcher_failed' => false]);
        $alerts->scan(['dispatcher_failed' => true]);
        $this->assertSame(1, $alerts->deliver());
        $this->assertDatabaseCount('notification_events', 2);
    }

    public function test_stalled_attempt_and_later_recovery_generate_one_alert(): void
    {
        $this->save();
        $attempt = $this->failedAttempt((string) now());
        DB::table('migration_attempts')->where('id', $attempt)->update([
            'status' => 'running', 'failure_reason' => null, 'finished_at' => null, 'deadline_at' => now(),
        ]);
        $requestId = DB::table('migration_attempts')->where('id', $attempt)->value('request_id');
        DB::table('migration_requests')->where('id', $requestId)->update(['status' => 'test_running']);
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->once();
        $alerts = new EmailAlerts($mailer);
        $alerts->scan();
        MigrationAttempt::recover();
        $alerts->scan();
        $this->assertDatabaseCount('notification_events', 1);
        $this->assertSame(1, $alerts->deliver());
    }

    public function test_abandoned_email_claim_is_retried_after_its_lease(): void
    {
        $this->save();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->once();
        $alerts = new EmailAlerts($mailer);
        $id = $alerts->enqueue('fixture-claim', 'operations', 'Fixture', 'Fixture body');
        DB::table('notification_events')->where('id', $id)->update([
            'status' => 'sending', 'attempts' => 1, 'claim_id' => (string) \Illuminate\Support\Str::uuid(),
            'claimed_until' => now()->addMinutes(5),
        ]);
        $this->assertSame(0, $alerts->deliver());
        $this->travel(6)->minutes();
        $this->assertSame(1, $alerts->deliver());
        $this->assertDatabaseHas('notification_events', ['id' => $id, 'status' => 'sent', 'attempts' => 2]);
    }

    public function test_saving_corrected_settings_rearms_exhausted_unsent_alerts(): void
    {
        $this->save();
        $alerts = $this->app->make(EmailAlerts::class);
        $id = $alerts->enqueue('fixture-exhausted', 'operations', 'Fixture', 'Fixture body');
        DB::table('notification_events')->where('id', $id)->update(['status' => 'failed', 'attempts' => 3, 'next_attempt_at' => null]);
        $this->save(['smtp_password' => 'replacement-fixture']);
        $this->assertDatabaseHas('notification_events', ['id' => $id, 'status' => 'pending', 'attempts' => 0]);
    }

    public function test_failed_emails_retry_with_backoff_and_stop_after_three_attempts(): void
    {
        $this->save();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldReceive('send')->times(3)->andThrow(new \RuntimeException('Private SMTP failure'));
        $alerts = new EmailAlerts($mailer);
        $alerts->scan(['dispatcher_failed' => true]);
        $this->assertSame(0, $alerts->deliver());
        $this->assertSame(0, $alerts->deliver());
        $this->travel(61)->seconds();
        $alerts->deliver();
        $this->travel(301)->seconds();
        $alerts->deliver();
        $this->travel(1)->day();
        $this->assertSame(0, $alerts->deliver());
        $this->assertDatabaseHas('notification_events', ['status' => 'failed', 'attempts' => 3, 'next_attempt_at' => null]);
    }

    public function test_disabled_notifications_do_not_send_and_cancel_pending_events(): void
    {
        $this->save();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldNotReceive('send');
        $alerts = new EmailAlerts($mailer);
        $alerts->scan(['dispatcher_failed' => true]);
        $this->save(['enabled' => '0', 'smtp_password' => '']);
        $this->assertSame(0, $alerts->deliver());
        $this->assertDatabaseHas('notification_events', ['status' => 'cancelled']);
        $this->save(['smtp_password' => '']);
        $alerts->scan(['dispatcher_failed' => true]);
        $this->assertDatabaseCount('notification_events', 2);
    }

    public function test_tls_modes_do_not_silently_fall_back_to_plaintext(): void
    {
        $this->save();
        $settings = NotificationSettings::get();
        $mailer = new NotificationMailer();
        $starttls = $mailer->transport($settings);
        $this->assertTrue($starttls->isAutoTls());
        $this->assertTrue($starttls->isTlsRequired());
        $this->assertFalse($starttls->getStream()->isTLS());
        $implicit = $mailer->transport(['encryption' => 'smtps'] + $settings);
        $this->assertTrue($implicit->getStream()->isTLS());
        $this->assertTrue($implicit->isTlsRequired());
        $plain = $mailer->transport(['encryption' => 'none'] + $settings);
        $this->assertFalse($plain->isAutoTls());
        $this->assertFalse($plain->isTlsRequired());
    }

    public function test_retired_backup_alerts_are_cancelled_without_changing_smtp_or_migration_alerts(): void
    {
        $this->save();
        $settings = NotificationSettings::get();
        $mailer = Mockery::mock(NotificationMailer::class);
        $mailer->shouldNotReceive('send');
        $alerts = new EmailAlerts($mailer);
        $backup = $alerts->enqueue('operation:backup_failed:1', 'operations', 'Legacy backup', 'Legacy');
        $restore = $alerts->enqueue('operation:restore_stale:1', 'operations', 'Legacy restore', 'Legacy');
        $this->assertSame(0, $alerts->deliver());
        $migrationEvent = $alerts->enqueue('migration:fixture', 'migration', 'Migration needs review', 'Fixture');
        DB::table('notification_incidents')->insert(['key' => 'backup_failed', 'active' => true, 'episode' => 1, 'updated_at' => now()]);
        $retirement = require base_path('database/migrations/2026_11_07_000004_retire_backup_alerts.php');
        $retirement->up();
        foreach ([$backup, $restore] as $id) {
            $this->assertDatabaseHas('notification_events', ['id' => $id, 'status' => 'cancelled', 'next_attempt_at' => null]);
        }
        $this->assertDatabaseHas('notification_events', ['id' => $migrationEvent, 'status' => 'pending']);
        $this->assertSame($settings['smtp_password'], NotificationSettings::get()['smtp_password']);
        $this->assertDatabaseMissing('notification_incidents', ['key' => 'backup_failed']);
        $this->get(self::PATH, $this->signInOperator())->assertOk()->assertSee('Migration dispatcher problems')
            ->assertDontSee('Backup, restore-check');
    }
}
