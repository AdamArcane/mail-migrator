<?php

namespace Tests;

use App\Support\GenericImapFolders;
use App\Support\GoogleImapFolders;
use App\Support\SourceMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class OperatorMailboxTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const FOLDERS = [['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://localhost', 'migrator.start_policy' => 'manual', 'migrator.preflight_required' => true,
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture',
        ]);
        $this->signInOperator();
        Http::preventStrayRequests();
        $this->mock(GenericImapFolders::class)->shouldReceive('discover')->andReturn(self::FOLDERS);
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')->andReturn(self::FOLDERS);
    }

    public function test_new_migration_only_issues_links_for_the_recipient_option(): void
    {
        $this->get('/operator/invitations/new')->assertOk()->assertSee('Where is the source mailbox?');
        $invitation = $this->post('/operator/invites', ['name' => 'Recipient', 'source_mode' => 'invite'])
            ->assertStatus(303)->headers->get('Location');
        $this->get($invitation)->assertOk()->assertSee('Invitation links');

        $direct = $this->newImap('Direct', 'Source', save: true);
        $job = $this->job($direct);
        $this->assertTrue((bool) $job->operator_source);
        $this->assertNull($job->operator_invitation_token);
        $this->assertSame('awaiting_start', $job->status);
        $this->assertSame(' password with spaces ', Crypt::decryptString($job->imap_password));
        $this->get($direct)->assertOk()->assertSee('Source')->assertDontSee('View links');
        $this->get($direct.'/links')->assertNotFound();

        $saved = DB::table('saved_destinations')->where('login', 'Source')->first();
        $second = $this->post('/operator/invites', ['name' => 'Saved source', 'source_mode' => 'saved', 'source_mailbox' => $saved->id])
            ->assertStatus(303)->headers->get('Location');
        $this->assertSame(143, $this->job($second)->imap_port);
        $this->from($second)->post($second.'/start', [
            'destination' => 'saved:'.$saved->id, 'folders' => ['INBOX'],
            'source_review_token' => SourceMailbox::reviewToken($this->job($second)->id, $this->job($second)),
        ])->assertSessionHasErrors('destination');

        $third = $this->newImap('Temporary', 'Other');
        $this->assertDatabaseMissing('saved_destinations', ['login' => 'Other']);
        $this->queue($third, 'saved:'.$saved->id);
        $queued = $this->job($third);
        $scope = json_decode($queued->test_job_scope, true);
        $this->assertSame('starttls', $scope['destination_security']);
        $this->assertSame(143, $scope['destination_port']);
        $this->assertSame('preflight_requested', $queued->status);
        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, Artisan::call('migrator:imap-test', $this->claimArguments($queued, (string) Str::uuid())));
        $this->assertSame(" password with spaces \n password with spaces \n", Artisan::output());
    }

    public function test_oauth_mailbox_reuses_one_grant_on_either_side_and_requires_reconnect_after_revocation(): void
    {
        $create = $this->post('/operator/invites', ['name' => 'OAuth source', 'source_mode' => 'new'])
            ->assertStatus(303)->headers->get('Location');
        $this->authorizeGoogle($create, 'oauth@example.com', renewable: true);
        $setup = $this->post($create.'/confirm', ['save_mailbox' => '1'])->assertStatus(303)->headers->get('Location');
        $oauthSource = $this->job($setup);
        $this->get($setup)->assertOk()->assertSee('oauth@example.com')->assertSee('Connect a new destination mailbox');
        $saved = DB::table('saved_destinations')->where('login', 'oauth@example.com')->first();
        $this->assertSame($oauthSource->source_mailbox_id, $saved->connection_id);
        $this->assertNull($saved->encrypted_password);
        $reuse = $this->post('/operator/invites', ['name' => 'Saved OAuth source', 'source_mode' => 'saved', 'source_mailbox' => $saved->id])
            ->assertStatus(303)->headers->get('Location');
        $this->assertSame($saved->connection_id, $this->job($reuse)->source_mailbox_id);

        $destinationSetup = $this->newImap('OAuth destination', 'Source');
        $this->queue($destinationSetup, 'saved:'.$saved->id);
        $job = $this->job($destinationSetup);
        $this->assertSame($saved->connection_id, $job->destination_mailbox_id);
        $this->assertNull($job->destination_password);

        $attempt = (string) Str::uuid();
        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, Artisan::call('migrator:imap-test', $this->claimArguments($job, $attempt)));
        $this->assertSame(" password with spaces \nfirst-access\n", Artisan::output());
        $this->assertSame(1, Artisan::call('migrator:imap-test', [
            'id' => $job->id, 'action' => 'renew-destination', '--attempt' => (string) Str::uuid(),
        ]));

        DB::table('mailbox_connections')->where('id', $saved->connection_id)->update(['google_token_expires_at' => now()->subSecond()]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'rotated-access', 'expires_in' => 3600, 'refresh_token' => 'rotated-refresh',
            ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => 'oauth@example.com', 'email_verified' => true]),
        ]);
        $renew = ['id' => $job->id, 'action' => 'renew-destination', '--attempt' => $attempt];
        $this->assertSame(0, Artisan::call('migrator:imap-test', $renew));
        $this->assertStringStartsWith("rotated-access\n", Artisan::output());
        $this->assertSame('rotated-refresh', Crypt::decryptString(DB::table('mailbox_connections')->where('id', $saved->connection_id)->value('google_refresh_token')));

        $worker = ['id' => $job->id, '--attempt' => $attempt];
        $this->assertSame(0, Artisan::call('migrator:imap-test', $worker + ['action' => 'heartbeat', '--phase' => 'preview']));
        $this->assertSame(0, Artisan::call('migrator:imap-test', $worker + ['action' => 'progress', '--total' => '1']));
        $this->assertSame(0, Artisan::call('migrator:imap-test', $worker + ['action' => 'preflight-succeeded']));
        $this->post($destinationSetup.'/preflight/approve', ['preflight_id' => $attempt])->assertRedirect($destinationSetup);
        $copy = (string) Str::uuid();
        $this->assertSame(0, Artisan::call('migrator:imap-test', array_replace($this->claimArguments($job, $copy), ['action' => 'claim-queued-google'])));
        $this->assertSame(" password with spaces \nrotated-access\n", Artisan::output());

        DB::table('mailbox_connections')->where('id', $saved->connection_id)->update(['google_token_expires_at' => now()->subSecond()]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->assertSame(1, Artisan::call('migrator:imap-test', array_replace($renew, ['--attempt' => $copy])));
        $this->get('/operator/destinations')->assertOk()->assertSee('Reconnect required')->assertDontSee('rotated-refresh');
        $this->assertDatabaseHas('saved_destinations', ['id' => $saved->id, 'connection_id' => $saved->connection_id]);
        $this->get($setup)->assertOk()->assertSee('Reconnect source mailbox');
    }

    public function test_access_only_oauth_can_be_used_as_a_new_destination_but_cannot_be_saved(): void
    {
        $setup = $this->newImap('One-time OAuth destination', 'Source');
        $connection = $this->get($setup.'/destination')->assertStatus(303)->headers->get('Location');
        $this->authorizeGoogle($connection, 'temporary@example.com', renewable: false);
        $this->get($connection)->assertOk()->assertSee('did not grant renewable access')->assertDontSee('Save to Mailboxes');
        $this->from($connection)->post($connection.'/confirm', ['save_mailbox' => '1'])->assertSessionHasErrors('connection');
        $this->post($connection.'/confirm')->assertRedirect($setup);
        $this->assertDatabaseMissing('saved_destinations', ['login' => 'temporary@example.com']);

        $this->get($setup)->assertOk()->assertSee('temporary@example.com');
        $this->queue($setup, 'connected:'.$this->job($setup)->destination_draft_id);
        $job = $this->job($setup);
        $this->assertSame(900, \App\Support\WorkerLimits::forRequest($job)['max_seconds']);
        $this->assertFalse(\App\Support\WorkerLimits::forRequest($job)['destination_renewable']);
    }

    public function test_existing_transfer_can_finish_while_shared_mailbox_schema_is_pending(): void
    {
        $schema = require database_path('migrations/2026_11_09_000006_add_shared_mailboxes.php');
        $schema->down();
        $invite = \App\Support\TestInvitation::issue('manual', true, 'Existing transfer');
        $id = $invite['id'];
        DB::table('migration_requests')->where('id', $id)->update([
            'status' => 'test_running', 'google_authorized_email' => 'source@example.com',
            'expected_source_email' => 'source@example.com', 'google_connection_id' => (string) Str::uuid(),
            'google_token' => Crypt::encryptString('fixture-token'), 'google_token_expires_at' => now()->addHour(),
        ]);
        $attempt = (string) Str::uuid();
        \App\Support\MigrationAttempt::record($attempt, $id);

        $this->get('/operator/requests/'.$id)->assertOk()->assertSee('Existing transfer');
        $this->get('/operator/invitations/new')->assertOk()->assertSee('Request access from the recipient')->assertDontSee('Use a saved mailbox');
        $this->artisan('migrator:imap-test', ['id' => $id, 'action' => 'succeeded', '--attempt' => $attempt])->assertSuccessful();
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'test_succeeded']);

        $ciphertext = Crypt::encryptString('legacy password');
        $saved = DB::table('saved_destinations')->insertGetId(['host' => 'old.example.com', 'login' => 'Old', 'encrypted_password' => $ciphertext]);
        $schema->up();
        $this->assertDatabaseHas('saved_destinations', [
            'id' => $saved, 'host' => 'old.example.com', 'login' => 'Old', 'encrypted_password' => $ciphertext,
            'provider' => 'imap', 'security' => 'tls',
        ]);
    }

    private function authorizeGoogle(string $connection, string $login, bool $renewable): void
    {
        $this->get($connection)->assertOk()->assertSee('Google')->assertSee('Other email (IMAP)');
        $this->post($connection, ['provider' => 'google'])->assertRedirect($connection);
        $flow = session('operator_mailboxes.'.basename($connection).'.oauth');
        $this->get($connection)->assertOk()->assertSee('Continue to provider');
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'first-access', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/',
            ] + ($renewable ? ['refresh_token' => 'first-refresh'] : [])),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => $login, 'email_verified' => true]),
        ]);
        $this->get('/oauth/google/callback?code=fixture&state='.$flow['state'])->assertRedirect($connection);
        $this->get('/oauth/google/callback?code=fixture&state='.$flow['state'])->assertNotFound();
        $this->get($connection)->assertOk()->assertSee($login)->assertDontSee('first-access');
    }

    private function newImap(string $name, string $login, bool $save = false): string
    {
        $flow = $this->post('/operator/invites', ['name' => $name, 'source_mode' => 'new'])
            ->assertStatus(303)->headers->get('Location');
        $this->get($flow.'?provider=imap')->assertOk()->assertSee('STARTTLS');
        return $this->post($flow, [
            'provider' => 'imap', 'host' => 'imap.example.com', 'login' => $login,
            'security' => 'starttls', 'password' => ' password with spaces ', 'save_mailbox' => $save,
        ])->assertStatus(303)->headers->get('Location');
    }

    private function job(string $setup): object
    {
        return DB::table('migration_requests')->where('id', basename($setup))->first();
    }

    private function queue(string $setup, string $destination): void
    {
        $job = $this->job($setup);
        $this->post($setup.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($job->id, $job), 'destination' => $destination, 'folders' => ['INBOX'],
        ])->assertRedirect($setup);
    }

    private function claimArguments(object $job, string $attempt): array
    {
        return ['id' => $job->id, 'action' => 'claim-preflight-google', '--attempt' => $attempt, '--scope-hash' => hash('sha256', $job->test_job_scope)];
    }
}
