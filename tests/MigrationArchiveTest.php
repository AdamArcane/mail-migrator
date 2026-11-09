<?php

namespace Tests;

use App\Support\MigrationAttempt;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MigrationArchiveTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    protected function setUp(): void
    {
        parent::setUp();
        config(['migrator.start_policy' => 'manual', 'google-oauth.client_id' => 'fixture.apps.googleusercontent.com',
            'google-oauth.client_secret' => 'fixture']);
    }

    public function test_archive_preserves_status_and_moves_record_to_read_only_archived_view(): void
    {
        $invite = TestInvitation::issue('manual', true, 'Archive me');
        DB::table('migration_requests')->where('id', $invite['id'])->update(['status' => 'test_requested']);
        $this->get('/operator/requests/'.$invite['id'].'/links?modal=1', $this->signInOperator())
            ->assertOk()->assertSee('Direct invitation URL')->assertDontSee('<html', false);
        $this->get('/operator/requests/'.$invite['id'], $this->signInOperator())
            ->assertOk()->assertSee('data-modal-title="Invitation links"', false);
        $this->post('/operator/requests/'.$invite['id'].'/archive', [], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $invite['id'], 'status' => 'test_requested']);
        $this->assertNotNull(DB::table('migration_requests')->where('id', $invite['id'])->value('archived_at'));
        $this->get('/operator', $this->signInOperator())->assertOk()->assertDontSee('Archive me')
            ->assertSee('action="/operator/requests/'.$invite['id'].'/restore"', false)
            ->assertSee('Undo migration archive');
        $this->get('/operator/archived', $this->signInOperator())->assertOk()->assertSee('Archive me')->assertSee('Restore');
        $this->get('/operator/requests/'.$invite['id'], $this->signInOperator())->assertOk()
            ->assertSee('read-only')->assertDontSee('Pause migration')->assertDontSee('Cancel migration');
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->artisan('migrator:queued-mode', ['id' => $invite['id']])->assertExitCode(1);
        $this->post('/operator/requests/'.$invite['id'].'/pause', [], $this->signInOperator())->assertConflict();
        $this->post('/operator/requests/'.$invite['id'].'/start', [], $this->signInOperator())->assertConflict();

        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertOk()->assertSee('archived and read-only')->assertDontSee('Save note');
        $this->post('/migration/'.$invite['id'].'/note', ['recipient_note' => 'change'])->assertConflict();
        $this->post('/migration/'.$invite['id'].'/authorize', ['provider' => 'google'])->assertConflict();

        $this->post('/operator/requests/'.$invite['id'].'/restore', ['undo' => '1'], $this->signInOperator())
            ->assertStatus(303)->assertRedirect('/operator');
        $this->assertDatabaseHas('migration_requests', ['id' => $invite['id'], 'status' => 'test_requested', 'archived_at' => null]);
        $this->get('/operator', $this->signInOperator())->assertOk()->assertSee('Archive me');
    }

    public function test_running_and_stopping_work_cannot_be_archived_or_deleted(): void
    {
        foreach (['preflight_running', 'test_running', 'pause_requested', 'cancel_requested'] as $status) {
            $invite = TestInvitation::issue('manual', true, $status);
            DB::table('migration_requests')->where('id', $invite['id'])->update(['status' => $status]);
            $this->post('/operator/requests/'.$invite['id'].'/archive', [], $this->signInOperator())->assertConflict();
            $this->get('/operator/requests/'.$invite['id'].'/delete', $this->signInOperator())->assertConflict();
            $this->post('/operator/requests/'.$invite['id'].'/delete', ['confirmation' => 'DELETE'], $this->signInOperator())->assertConflict();
            $this->assertDatabaseHas('migration_requests', ['id' => $invite['id'], 'archived_at' => null]);
        }
    }

    public function test_confirmed_delete_removes_record_attempts_connection_events_and_alerts(): void
    {
        $invite = TestInvitation::issue('manual', true, 'Delete me');
        $attempt = (string) Str::uuid();
        MigrationAttempt::record($attempt, $invite['id'], ['max_seconds' => 3600, 'max_bytes' => 1000, 'renewable' => false]);
        DB::table('migration_attempts')->where('id', $attempt)->update(['status' => 'failed', 'finished_at' => now()]);
        DB::table('migration_requests')->where('id', $invite['id'])->update(['status' => 'test_failed']);
        DB::table('source_connection_events')->insert(['request_id' => $invite['id'], 'provider' => 'imap',
            'host' => 'mx.example.com', 'port' => 993, 'security' => 'tls', 'outcome' => 'failed', 'created_at' => now()]);
        DB::table('notification_events')->insert(['id' => (string) Str::uuid(), 'event_key' => 'migration:'.$attempt,
            'category' => 'migration', 'subject' => 'Test', 'body' => 'Test', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now()]);

        $this->get('/operator/requests/'.$invite['id'].'/delete', $this->signInOperator())->assertOk()->assertSee('cannot be undone');
        $this->get('/operator/requests/'.$invite['id'].'/delete?modal=1', $this->signInOperator())
            ->assertOk()->assertSee('name="confirmation"', false)->assertDontSee('<html', false);
        $this->post('/operator/requests/'.$invite['id'].'/delete', ['confirmation' => 'delete'], $this->signInOperator())->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('migration_requests', ['id' => $invite['id']]);
        $this->post('/operator/requests/'.$invite['id'].'/delete', ['confirmation' => 'DELETE'], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseMissing('migration_requests', ['id' => $invite['id']]);
        $this->assertDatabaseMissing('migration_attempts', ['request_id' => $invite['id']]);
        $this->assertDatabaseMissing('source_connection_events', ['request_id' => $invite['id']]);
        $this->assertDatabaseMissing('notification_events', ['event_key' => 'migration:'.$attempt]);
        $this->get('/operator/requests/'.$invite['id'], $this->signInOperator())->assertNotFound();
    }
}
