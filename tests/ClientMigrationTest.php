<?php

namespace Tests;

use App\Support\GoogleImapFolders;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class ClientMigrationTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    public function test_manual_job_requires_mock_consent_and_operator_start(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;

        $this->get($status)->assertNotFound();
        $this->post($status.'/mock/google')->assertNotFound();
        $this->get('/invite/'.str_repeat('b', 64))->assertNotFound();
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);

        $this->get($job->link)->assertStatus(303)->assertHeader('Location', $status);
        $this->get($status)->assertOk()->assertDontSee('target="_blank"', false);
        $this->get($status.'/mock/google')->assertOk()->assertSee('Simulate Google authorization');
        $this->get($status.'/mock/unknown')->assertNotFound();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization']);

        $this->post($status.'/mock/google')->assertStatus(303);
        $this->get($status)->assertOk()->assertSee('Waiting for operator approval');
        $this->post($status.'/mock/microsoft')->assertConflict();
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'status' => 'awaiting_start',
            'mock_provider' => 'google',
            'queued_at' => null,
        ]);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(0);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Queued in test mode');
        $this->assertNotNull(DB::table('migration_requests')->where('id', $job->id)->value('queued_at'));
    }

    public function test_automatic_policy_is_saved_per_request_and_queues_once(): void
    {
        $job = $this->invite('automatic');
        $status = '/migration/'.$job->id;
        config(['migrator.start_policy' => 'manual']);

        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/microsoft')->assertStatus(303);
        $this->post($status.'/mock/microsoft')->assertConflict();
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'start_policy' => 'automatic',
            'status' => 'queued',
            'mock_provider' => 'microsoft',
        ]);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
    }

    public function test_revoked_invitation_blocks_existing_session_and_operator_start(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;

        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:revoke', ['id' => $job->id])->assertExitCode(0);
        $this->get($job->link)->assertNotFound();
        $this->get($status)->assertNotFound();
        $this->post($status.'/mock/google')->assertNotFound();
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
    }

    public function test_expired_invitation_and_other_requests_are_inaccessible(): void
    {
        $first = $this->invite('manual');
        $second = $this->invite('automatic');

        $this->get($first->link)->assertStatus(303);
        $this->get('/migration/'.$second->id)->assertNotFound();
        $this->travel(8)->days();
        $this->get($first->link)->assertNotFound();
        $this->get('/migration/'.$first->id)->assertNotFound();
    }

    public function test_invalid_policy_does_not_issue_an_invitation(): void
    {
        config(['migrator.start_policy' => 'unexpected']);

        $this->artisan('migrator:invite')->assertExitCode(1);
        $this->assertDatabaseCount('migration_requests', 0);
    }

    public function test_expired_attempt_is_recovered_and_late_results_cannot_finish_a_retry(): void
    {
        $job = $this->invite('manual');
        $this->get($job->link);
        $this->post('/migration/'.$job->id.'/mock/google');
        $old = 'aaaaaaaa-1111-4111-8111-111111111111';
        $new = 'bbbbbbbb-1111-4111-8111-111111111111';
        $command = fn ($action, $attempt) => $this->artisan('migrator:imap-test', [
            'id' => $job->id, 'action' => $action, '--attempt' => $attempt,
        ]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim'])->assertExitCode(1);
        $command('claim', $old)->assertExitCode(0);
        $command('claim', $new)->assertExitCode(1);
        $this->artisan('migrator:recover-tests')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_running']);
        $command('succeeded', $new)->assertExitCode(1);
        $this->travel(21)->minutes();
        $command('check', $old)->assertExitCode(1);
        $command('succeeded', $old)->assertExitCode(1);
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->assertDatabaseHas('migration_attempts', ['id' => $old, 'status' => 'failed', 'failure_reason' => 'interrupted']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_failed']);
        $command('claim', $new)->assertExitCode(1);
        // Simulate a new operator-approved attempt after reauthorization.
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'awaiting_start']);
        $command('claim', $old)->assertExitCode(1);
        $command('claim', $new)->assertExitCode(0);
        $command('failed', $old)->assertExitCode(1);
        $command('succeeded', $old)->assertExitCode(1);
        $command('succeeded', $new)->assertExitCode(0);
        $this->artisan('migrator:recover-tests')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_succeeded']);
        $this->assertDatabaseCount('migration_attempts', 2);
    }

    public function test_manual_worker_claim_is_exclusive_and_status_is_visible(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;
        $transition = fn (string $action) => $this->artisan('migrator:imap-test', [
            'id' => $job->id,
            '--attempt' => $job->id, 'action' => $action,
        ]);

        $transition('claim')->assertExitCode(1);
        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/google')->assertStatus(303);
        $transition('claim')->assertExitCode(0);
        $transition('claim')->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Migration in progress');
        $transition('succeeded')->assertExitCode(0);
        $transition('failed')->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Migration complete');
    }

    public function test_worker_refuses_automatic_requests_and_reports_failure(): void
    {
        $auto = $this->invite('automatic');
        $this->get($auto->link)->assertStatus(303);
        $this->post('/migration/'.$auto->id.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:imap-test', ['id' => $auto->id, '--attempt' => $auto->id, 'action' => 'claim'])->assertExitCode(1);

        $manual = $this->invite('manual');
        $this->get($manual->link)->assertStatus(303);
        $status = '/migration/'.$manual->id;
        $this->post($status.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:imap-test', ['id' => $manual->id, '--attempt' => $manual->id, 'action' => 'claim'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $manual->id, '--attempt' => $manual->id, 'action' => 'failed'])->assertExitCode(0);
        $this->get($status)->assertOk()->assertSee('Migration needs review');
    }

    public function test_google_browser_consent_requires_manual_claim_and_consumes_token_once(): void
    {
        $this->configureGoogle();
        $job = $this->invite('manual', true);
        $status = '/migration/'.$job->id;

        $this->post($status.'/google')->assertNotFound();
        $this->get($job->link)->assertStatus(303);
        $this->get($status)->assertSee('Connect your mailbox')->assertDontSee('Simulate Google');
        $this->post($status.'/mock/google')->assertConflict();
        $response = $this->post($status.'/google')->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame('https://localhost/oauth/google/callback', $params['redirect_uri']);
        $this->assertSame('offline', $params['access_type']);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fixture-token',
                'expires_in' => 3600,
                'scope' => 'openid https://mail.google.com/',
            ]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'email' => 'test@example.com',
                'email_verified' => true,
            ]),
        ]);
        $this->get('/oauth/google/callback?state=wrong&code=fixture')->assertNotFound();
        Http::assertNothingSent();
        $callback = '/oauth/google/callback?state='.$params['state'].'&code=fixture';
        $this->get($callback)->assertStatus(303)->assertHeader('Location', $status);
        $this->get($callback)->assertNotFound();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $this->get($status)->assertSee('Google mailbox connected')->assertSee('Waiting for operator approval')
            ->assertDontSee('Authorize Google mailbox');
        $this->get('/embed/'.basename($job->link))->assertSee('Google mailbox connected')
            ->assertDontSee('Connect Google');
        $this->travel(56)->minutes();
        $this->get($status)->assertSee('Reconnect your Google mailbox')->assertDontSee('Google mailbox connected');
        $this->travelBack();
        $encrypted = DB::table('migration_requests')->where('id', $job->id)->value('google_token');
        $this->assertNotSame('fixture-token', $encrypted);
        $this->assertSame('fixture-token', Crypt::decryptString($encrypted));

        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
        $this->artisan('migrator:imap-test', ['id' => $job->id, '--attempt' => $job->id, 'action' => 'claim'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', ['id' => $job->id, '--attempt' => $job->id, 'action' => 'claim-google'])
            ->expectsOutput('fixture-token')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_running', 'google_token' => null]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, '--attempt' => $job->id, 'action' => 'claim-google'])->assertExitCode(1);
    }

    public function test_google_browser_consent_records_the_account_the_recipient_selects(): void
    {
        $this->configureGoogle();
        config(['migrator.start_policy' => 'automatic']);
        $this->artisan('migrator:invite', ['--google' => true])->assertExitCode(1);
        $job = $this->invite('manual', true);
        $status = '/migration/'.$job->id;
        $this->get($job->link)->assertStatus(303);
        $response = $this->post($status.'/google')->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fixture-token', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/',
            ]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'email' => 'different@example.com', 'email_verified' => true,
            ]),
        ]);
        $this->get('/oauth/google/callback?state='.$params['state'].'&code=fixture')->assertStatus(303);
        $this->get($status)->assertSee('Google mailbox connected')->assertSee('different@example.com');
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'awaiting_start', 'google_authorized_email' => 'different@example.com',
            'expected_source_email' => 'different@example.com',
        ]);
    }

    public function test_operator_controls_manual_queue_and_embed_is_read_only(): void
    {
        $this->configureGoogle();
        $job = $this->invite('manual', true);
        $embed = '/embed/'.basename($job->link);
        $this->get($embed)->assertOk()->assertSee('Connect your mailbox')
            ->assertSee('target="_top"', false)
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://portal.arcanetechct.com");
        $this->post($embed)->assertMethodNotAllowed();
        $this->guestOperator()->get('/operator')->assertRedirect('/operator/login');
        $this->guestOperator()->get('/operator', ['Tailscale-User-Login' => 'other@example.com'])->assertRedirect('/operator/login');
        $this->guestOperator()->get('/operator/destinations')->assertRedirect('/operator/login');
        $this->guestOperator()->post('/operator/destinations', ['host' => 'mx.example.com'])->assertRedirect('/operator/login');
        $this->get('/operator', $this->signInOperator())->assertOk()->assertSee('New migration')->assertDontSee('migration-name');
        $this->get('/operator/invitations/new', $this->signInOperator())->assertOk()
            ->assertSee('Migration name')->assertDontSee('name="source_email"', false)->assertSee('New migration');
        $this->post('/operator/invites', [], $this->signInOperator())->assertSessionHasErrors(['name']);
        $this->post('/operator/invites', ['name' => 'Unsupported', 'provider' => 'microsoft'], $this->signInOperator())
            ->assertSessionHasErrors('provider');
        $created = $this->post('/operator/invites', ['name' => 'Adam Test copy', 'provider' => 'google', 'source_email' => 'test@example.com'], $this->signInOperator())
            ->assertStatus(303);
        $links = $created->headers->get('Location');
        $this->guestOperator()->get($links)->assertRedirect('/operator/login');
        $linkPage = $this->get($links, $this->signInOperator())->assertOk()->assertSee('Adam Test copy')->assertSee('Copy iframe URL');
        preg_match('#https://localhost/embed/([a-f0-9]{64})#', $linkPage->getContent(), $match);
        $this->assertCount(2, $match);
        $this->get($links, $this->signInOperator())->assertSee('/embed/'.$match[1])->assertSee('/invite/'.$match[1]);
        $this->get('/operator', $this->signInOperator())->assertSee('Adam Test copy')->assertSee('View links')->assertDontSee($match[1]);
        $namedId = explode('/', $links)[3];
        $this->assertDatabaseHas('migration_requests', ['id' => $namedId, 'invitation_hash' => hash('sha256', $match[1])]);
        $this->artisan('migrator:revoke', ['id' => $namedId])->assertExitCode(0);
        $this->get($links, $this->signInOperator())->assertNotFound();
        $start = '/operator/requests/'.$job->id.'/start';
        $this->post($start, [], $this->signInOperator())->assertConflict();

        DB::table('migration_requests')->where('id', $job->id)->update([
            'status' => 'awaiting_start',
            'google_authorized_email' => 'test@example.com',
            'expected_source_email' => 'test@example.com',
            'google_token' => Crypt::encryptString('fixture-token'),
            'google_token_expires_at' => now()->addHour(),
        ]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, '--attempt' => $job->id, 'action' => 'claim-queued-google'])->assertExitCode(1);
        $this->guestOperator()->post($start)->assertRedirect('/operator/login');
        $selection = ['destination' => 'destination@example.com', 'folders' => ['Arcane-IMAP-Test']];
        $this->post($start, $selection + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $this->post($start, [], $this->signInOperator())->assertConflict();
        $this->get($embed)->assertSee('Migration queued');
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $this->artisan('migrator:imap-test', [
            'id' => $job->id, '--attempt' => $job->id, 'action' => 'claim-queued-google', '--scope-hash' => hash('sha256', $scope),
        ])
            ->expectsOutput('fixture-token')->assertExitCode(0);
        $this->get($embed)->assertSee('Migration in progress');

        $result = ['id' => $job->id, '--attempt' => $job->id, 'action' => 'succeeded', '--copied' => '1', '--skipped' => '7'];
        $this->artisan('migrator:imap-test', $result + ['--rerun-copied' => '1'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', $result + ['--rerun-copied' => '0'])->assertExitCode(0);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Attempt history')->assertSee('Succeeded');
        $this->get('/operator', $this->signInOperator())->assertSee('1 copied · 7 skipped')
            ->assertSee('Rerun added no duplicates (0 copied)');
    }

    public function test_two_scoped_jobs_keep_consent_and_worker_inputs_separate(): void
    {
        $this->configureGoogle();
        $first = [
            'name' => 'First copy', 'destination' => 'destination@example.com',
            'folders' => ['Arcane-IMAP-Test'],
        ];
        $second = [
            'name' => 'Second copy', 'destination' => 'second-destination@example.com',
            'folders' => ['Arcane-IMAP-Test', 'Arcane-IMAP-Test-2'],
        ];
        Http::fake([
            'oauth2.googleapis.com/token' => Http::sequence()
                ->push(['access_token' => 'first-token', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/'])
                ->push(['access_token' => 'second-token', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/']),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => 'test@example.com', 'email_verified' => true]),
        ]);
        $requests = [];
        foreach ([$first, $second] as $input) {
            $links = $this->post('/operator/invites', ['name' => $input['name'], 'provider' => 'google', 'source_email' => 'test@example.com'], $this->signInOperator())
                ->assertStatus(303)->headers->get('Location');
            $id = explode('/', $links)[3];
            $token = Crypt::decryptString(DB::table('migration_requests')->where('id', $id)->value('operator_invitation_token'));
            $setup = '/operator/requests/'.$id;
            $this->guestOperator()->get($setup)->assertRedirect('/operator/login');
            $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Waiting for the recipient')->assertDontSee('Start migration');
            $this->get('/invite/'.$token)->assertStatus(303);
            $google = $this->post('/migration/'.$id.'/google')->assertStatus(303);
            parse_str(parse_url($google->headers->get('Location'), PHP_URL_QUERY), $params);
            $this->assertContains('select_account', explode(' ', $params['prompt']));
            $this->assertContains('consent', explode(' ', $params['prompt']));
            $this->assertArrayNotHasKey('login_hint', $params);
            $this->get('/oauth/google/callback?state='.$params['state'].'&code=fixture')->assertStatus(303);
            $this->get('/operator', $this->signInOperator())->assertSee('Set up migration');
            $this->get($setup, $this->signInOperator())->assertOk()->assertSee('test@example.com')->assertSee('Destination mailbox')
                ->assertSee('Arcane-IMAP-Test-2')->assertSee('Run preflight')->assertDontSee('first-token')->assertDontSee('second-token');
            $this->artisan('migrator:imap-test', ['id' => $id, '--attempt' => $id, 'action' => 'claim-google'])->assertExitCode(1);
            $this->post($setup.'/start', $this->review($id), $this->signInOperator())->assertSessionHasErrors(['destination', 'folders']);
            $this->post($setup.'/start', ['destination' => 'unapproved@example.com', 'folders' => ['Inbox']] + $this->review($id), $this->signInOperator())
                ->assertSessionHasErrors(['destination', 'folders.0']);
            $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'awaiting_start', 'test_job_scope' => null]);
            $this->post($setup.'/start', $input + $this->review($id) + [
                'source' => 'tampered@example.com',
                'destination_host' => 'unapproved.example.com',
            ], $this->signInOperator())
                ->assertStatus(303)->assertHeader('Location', $setup);
            $this->post($setup.'/start', $first, $this->signInOperator())->assertConflict();
            $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Queued')->assertSee($input['destination'])->assertDontSee('Start migration');
            $requests[] = [$id, $input];
        }

        foreach ($requests as [$id, $input]) {
            $scope = [
                'source' => 'test@example.com',
                'destination' => $input['destination'],
                'destination_host' => $input['destination'] === 'destination@example.com' ? 'mx.example.com' : 'mx2.example.com',
                'folders' => $input['folders'],
            ];
            $this->artisan('migrator:test-scope', ['id' => $id])->expectsOutput(json_encode($scope))->assertExitCode(0);
            $claim = ['id' => $id, '--attempt' => $id, 'action' => 'claim-queued-google'];
            $this->artisan('migrator:imap-test', $claim + ['--scope-hash' => hash('sha256', 'null')])->assertExitCode(1);
            $this->artisan('migrator:imap-test', $claim + ['--scope-hash' => hash('sha256', json_encode($scope))])
                ->expectsOutput($input === $first ? 'first-token' : 'second-token')->assertExitCode(0);
        }
    }

    public function test_operator_can_save_or_use_browser_destinations_for_one_migration(): void
    {
        $this->configureGoogle();
        $manager = '/operator/destinations';
        $password = 'fixture <pass> & symbols';
        $destination = ['host' => 'mail.example.net', 'login' => 'new-user', 'password' => $password];

        $this->post($manager, ['host' => '127.0.0.1'] + $destination, $this->signInOperator())
            ->assertSessionHasErrors('host')->assertSessionMissing('_old_input.password');
        $this->post($manager, $destination, $this->signInOperator())->assertStatus(303);
        $saved = DB::table('saved_destinations')->where('login', 'new-user')->first();
        $this->assertNotSame($password, $saved->encrypted_password);
        $this->assertSame($password, Crypt::decryptString($saved->encrypted_password));
        $this->get($manager, $this->signInOperator())->assertOk()->assertSee('mail.example.net')->assertDontSee($password);

        $temporary = ['host' => 'temporary.example.net', 'login' => 'one-time-user', 'password' => $password];
        $inline = ['host' => 'saved.example.net', 'login' => 'inline-user', 'password' => $password];
        foreach ([
            ['destination' => 'saved:'.$saved->id],
            ['destination' => 'new'] + $temporary,
            ['destination' => 'new', 'save_destination' => '1'] + $inline,
        ] as $selection) {
            $job = $this->invite('manual', true);
            DB::table('migration_requests')->where('id', $job->id)->update([
                'status' => 'awaiting_start',
                'google_authorized_email' => 'test@example.com',
                'expected_source_email' => 'test@example.com',
                'google_token' => Crypt::encryptString('fixture-token'),
                'google_token_expires_at' => now()->addHour(),
            ]);
            $setup = '/operator/requests/'.$job->id;
            $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Connect a new destination mailbox')->assertDontSee($password);
            $this->post($setup.'/start', $selection + ['folders' => ['Arcane-IMAP-Test']] + $this->review($job->id), $this->signInOperator())->assertStatus(303);
            $queued = DB::table('migration_requests')->where('id', $job->id)->first();
            $scope = json_decode($queued->test_job_scope, true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($scope['managed_destination']);
            $this->assertSame($selection['host'] ?? $destination['host'], $scope['destination_host']);
            $this->assertSame($password, Crypt::decryptString($queued->destination_password));

            $this->withoutMockingConsoleOutput();
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('migrator:imap-test', [
                'id' => $job->id, '--attempt' => $job->id, 'action' => 'claim-queued-google', '--scope-hash' => hash('sha256', $queued->test_job_scope),
            ]));
            $this->assertSame("fixture-token\n".$password."\n", \Illuminate\Support\Facades\Artisan::output());
            $this->mockConsoleOutput = true;
            $this->assertDatabaseHas('migration_requests', [
                'id' => $job->id, 'status' => 'test_running', 'destination_password' => null,
            ]);
        }
        $this->assertDatabaseMissing('saved_destinations', ['login' => 'one-time-user']);
        $this->assertDatabaseHas('saved_destinations', ['login' => 'inline-user', 'host' => 'saved.example.net']);
    }

    public function test_operator_can_recover_failed_google_request_without_starting_it(): void
    {
        $this->configureGoogle();
        $job = $this->invite('manual', true);
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_running', 'expected_source_email' => 'original@example.com', 'google_authorized_email' => 'original@example.com']);
        \App\Support\MigrationAttempt::record($job->id, $job->id);
        $result = ['id' => $job->id, '--attempt' => $job->id, 'action' => 'failed'];
        $this->artisan('migrator:imap-test', $result + ['--reason' => 'raw worker output'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', $result + ['--reason' => 'folder_missing'])->assertExitCode(0);
        $this->get('/operator', $this->signInOperator())->assertSee('A selected source folder was not visible over IMAP')
            ->assertSee('Request fresh authorization');
        $action = '/operator/requests/'.$job->id.'/reauthorize';
        $this->guestOperator()->post($action)->assertRedirect('/operator/login');
        $this->post($action, [], $this->signInOperator())->assertStatus(303);
        $this->post($action, [], $this->signInOperator())->assertConflict();
        $this->post('/operator/requests/'.$job->id.'/start', [], $this->signInOperator())->assertConflict();
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'awaiting_authorization',
            'test_failure_reason' => null, 'google_token' => null,
        ]);
        $this->get($job->link)->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertSee('Reconnect to resume your migration')->assertSee('original@example.com');
    }

    public function test_setup_lists_the_discovered_hierarchy_and_refreshes_without_queuing(): void
    {
        $this->configureGoogle();
        $job = $this->invite('manual', true);
        $setup = '/operator/requests/'.$job->id;
        DB::table('migration_requests')->where('id', $job->id)->update([
            'status' => 'awaiting_start',
            'google_authorized_email' => 'test@example.com',
            'expected_source_email' => 'test@example.com',
            'google_token' => Crypt::encryptString('fixture-token'),
            'google_token_expires_at' => now()->addHour(),
            'source_folders' => '["Arcane-IMAP-Test"]',
        ]);

        $path = 'Projects/2026, Q4 ';
        $archive = 'Projects/Archive ';
        $imap = \Mockery::mock(GoogleImapFolders::class);
        $imap->shouldReceive('discover')->twice()->with('test@example.com', 'fixture-token')
            ->andReturn([
                $this->mailbox('[Gmail]/All Mail'),
                $this->mailbox('Projects', false),
                $this->mailbox($path),
            ], [$this->mailbox($archive), $this->mailbox('[Gmail]/All Mail')]);
        $this->app->instance(GoogleImapFolders::class, $imap);
        $this->guestOperator()->get($setup)->assertRedirect('/operator/login');
        $setupPage = $this->get($setup, $this->signInOperator())->assertOk()->assertSee('All Mail')->assertSee('value="'.$path.'"', false)
            ->assertSeeInOrder(['folder-group">Projects</span>', '<ul class="source-folder-tree"', 'value="'.$path.'"'], false)
            ->assertDontSee('value="Projects"', false)->assertDontSee('Arcane-IMAP-Test')
            ->assertDontSee('Exclude selected folders');
        $document = new \DOMDocument();
        @$document->loadHTML($setupPage->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertCount(1, $xpath->query('//details[@id="setup-mailboxes" and @open]'));
        $this->assertCount(2, $xpath->query('//details[(@id="setup-folders" or @id="setup-copy-controls") and not(@open)]'));
        $this->assertCount(2, $xpath->query('//details[@id="setup-folders"]//input[@name="folders[]" and @checked]'));
        $setupPage->assertSee('2 folders to migrate')->assertSee('name="folder_overrides" value="[]"', false);
        $this->post($setup.'/start', [
            'destination' => 'destination@example.com', 'folders' => ['Projects'],
        ] + $this->review($job->id), $this->signInOperator())->assertSessionHasErrors('folders.0');
        $this->get($setup.'?refresh_folders=1', $this->signInOperator())->assertOk()->assertSee('value="'.$archive.'"', false)
            ->assertDontSee('value="'.$path.'"', false)->assertSee('0 folders to migrate');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start']);
        $this->post($setup.'/start', [
            'destination' => 'destination@example.com', 'folders' => [$archive],
            'date_from' => '2024-01-01', 'date_through' => '2024-01-31',
            'folder_mapping' => $archive.'=Imported Archive',
            'gmail_labels' => 'skip_duplicates',
        ] + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $saved = json_decode($scope, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$archive], $saved['folders']);
        $this->assertSame([$archive => 'Imported Archive'], $saved['folder_mapping']);
        $this->assertSame('2024-01-01', $saved['date_from']);
        $this->assertSame('2024-01-31', $saved['date_through']);
        $this->assertSame('skip_duplicates', $saved['gmail_labels']);
        $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Imported Archive')->assertSee('Copy messages once across selected labels');
    }

    public function test_google_imap_discovery_keeps_paths_delimiters_and_selectability(): void
    {
        $this->configureGoogle();
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, "* OK Google IMAP ready\r\nA1 OK Authenticated\r\n"
            ."* LIST (\\Noselect) \"/\" \"[Gmail]\"\r\n"
            ."* LIST (\\HasNoChildren) \"/\" {16}\r\nArcane-IMAP-Test\r\n"
            ."* LIST () \"/\" \"[Gmail]/All Mail\"\r\n"
            ."* LIST () NIL \"One \\\"quoted\\\" name\"\r\nA2 OK List completed\r\n");
        $imap = new class($client) extends GoogleImapFolders
        {
            public function __construct(private mixed $socket) {}

            protected function connect()
            {
                return $this->socket;
            }
        };
        try {
            $this->assertSame([
                $this->mailbox('[Gmail]', false),
                $this->mailbox('Arcane-IMAP-Test'),
                $this->mailbox('[Gmail]/All Mail'),
                ['name' => 'One "quoted" name', 'delimiter' => null, 'selectable' => true],
            ], $imap->discover('test@example.com', 'fixture-token'));
            $this->assertSame('A1 AUTHENTICATE XOAUTH2 '.base64_encode("user=test@example.com\x01auth=Bearer fixture-token\x01\x01")
                ."\r\n".'A2 LIST "" "*"'."\r\n", stream_get_contents($server));
        } finally {
            fclose($server);
        }
    }

    private function review(string $id): array
    {
        $connection = DB::table('migration_requests')->where('id', $id)->first(['google_authorized_email', 'google_token', 'google_connection_id']);
        return ['source_review_token' => \App\Support\SourceMailbox::reviewToken($id, $connection)];
    }

    private function configureGoogle(): void
    {
        config([
            'app.url' => 'https://localhost',
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com',
            'google-oauth.client_secret' => 'fixture-secret',
            'google-oauth.test_email' => 'test@example.com',
            'migrator.test_destinations' => '{"destination@example.com":"mx.example.com","second-destination@example.com":"mx2.example.com"}',
        ]);
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')
            ->andReturn([$this->mailbox('Arcane-IMAP-Test'), $this->mailbox('Arcane-IMAP-Test-2')])->byDefault();
    }

    private function mailbox(string $name, bool $selectable = true): array
    {
        return ['name' => $name, 'delimiter' => '/', 'selectable' => $selectable];
    }

    private function invite(string $policy, bool $google = false): object
    {
        config(['migrator.start_policy' => $policy]);
        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('migrator:invite', ['--google' => $google]));
        $output = trim(\Illuminate\Support\Facades\Artisan::output());
        [$idLine, $url] = explode("\n", $output);
        $id = substr($idLine, strlen('Request: '));
        $link = parse_url($url, PHP_URL_PATH);
        $token = basename($link);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'invitation_hash' => hash('sha256', $token)]);
        $this->mockConsoleOutput = true;

        return (object) ['id' => $id, 'link' => $link];
    }
}
