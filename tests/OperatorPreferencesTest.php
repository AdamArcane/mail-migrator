<?php

namespace Tests;

use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class OperatorPreferencesTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    public function test_preferences_are_saved_for_the_signed_in_operator_and_applied_to_the_workspace(): void
    {
        $invite = TestInvitation::issue('manual', true, 'Preferences example');
        $migration = '/operator/requests/'.$invite['id'];
        DB::table('migration_requests')->where('id', $invite['id'])->update([
            'archived_at' => '2026-07-15 01:30:00',
            'test_job_scope' => json_encode(['folders' => ['INBOX'], 'date_from' => '2026-07-15'], JSON_THROW_ON_ERROR),
        ]);

        $this->get('/operator', $this->signInOperator('operator'))->assertOk()
            ->assertSee('href="/operator/preferences"', false);
        $this->get('/operator/preferences')->assertOk()->assertSee('Regional settings');
        $this->post('/operator/preferences', [
            'theme' => 'dark',
            'date_format' => 'day-first',
            'time_format' => '12-hour',
            'timezone' => 'America/New_York',
        ])->assertRedirect('/operator/preferences');

        $this->get($migration, $this->signInOperator('operator'))->assertOk()
            ->assertSee('data-theme="dark"', false)
            ->assertSee('datetime="2026-07-14T21:30:00-04:00">14/07/2026 9:30:00 PM EDT', false)
            ->assertSee('datetime="2026-07-15">15/07/2026', false);
        $this->get($migration, $this->signInOperator())->assertOk()
            ->assertSee('data-theme="system"', false)
            ->assertSee('2026-07-15 01:30:00 UTC');
    }

    public function test_preferences_require_an_operator_session_and_supported_values(): void
    {
        $this->get('/operator/preferences')->assertRedirect('/operator/login');
        $this->post('/operator/preferences')->assertRedirect('/operator/login');
        $this->postJson('/operator/preferences', [
            'theme' => 'sepia',
            'date_format' => 'unknown',
            'time_format' => 'unknown',
            'timezone' => 'Unknown/City',
        ], $this->signInOperator('operator'))->assertUnprocessable()
            ->assertJsonValidationErrors(['theme', 'date_format', 'time_format', 'timezone']);
        $this->assertDatabaseHas('operators', ['email' => 'fixture-operator@example.com', 'preferences' => null]);
    }
}
