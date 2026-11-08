<?php

namespace Tests;

use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class OperatorWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function headers(): array
    {
        config(['migrator.operator_login' => 'operator@example.com']);
        return ['Tailscale-User-Login' => 'operator@example.com'];
    }

    public function test_overview_requires_operator_identity_and_renders_empty_workspace(): void
    {
        $headers = $this->headers();
        $this->get('/operator/overview')->assertForbidden();
        $this->get('/operator/overview', $headers)->assertOk()->assertSee('Arcane Mail Migrator')
            ->assertSee('Every migration, in view.')->assertSee('No active work')
            ->assertSee('aria-current="page"', false)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_overview_counts_current_records_and_preserves_finished_results_after_expiry(): void
    {
        $headers = $this->headers();
        $states = ['awaiting_start', 'test_running', 'awaiting_authorization', 'test_succeeded', 'cancelled'];
        foreach ($states as $state) {
            $job = TestInvitation::issue('manual', true, $state);
            DB::table('migration_requests')->where('id', $job['id'])->update(['status' => $state]);
        }
        $expired = TestInvitation::issue('manual', true, 'Old request');
        DB::table('migration_requests')->where('id', $expired['id'])->update(['status' => 'test_failed', 'expires_at' => now()->subDay()]);
        $this->get('/operator/overview', $headers)->assertOk()
            ->assertViewHas('counts', ['attention' => 1, 'active' => 1, 'waiting' => 1, 'complete' => 1, 'cancelled' => 1, 'expired' => 1]);
        DB::table('migration_requests')->where('status', 'test_succeeded')->update(['expires_at' => now()->subDay()]);
        $this->get('/operator?status=complete', $headers)->assertOk()->assertSee('Complete')->assertDontSee('Expired or revoked');
    }

    public function test_list_search_filters_pagination_and_secret_exclusion(): void
    {
        $headers = $this->headers();
        for ($i = 0; $i < 23; $i++) {
            TestInvitation::issue('manual', true, 'Matching migration '.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }
        $other = TestInvitation::issue('manual', true, 'Other migration');
        DB::table('migration_requests')->where('id', $other['id'])->update(['status' => 'test_failed', 'google_authorized_email' => 'find-me@example.com']);
        $this->get('/operator?q=Matching&status=waiting', $headers)->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->total() === 23 && $jobs->count() === 20)
            ->assertSee('Page 1 of 2')->assertSee('q=Matching', false)->assertSee('status=waiting', false)
            ->assertDontSee('Other migration')->assertDontSee($other['token']);
        $this->get('/operator?q=Matching&status=waiting&page=2', $headers)->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->count() === 3)->assertSee('Page 2 of 2');
        $this->get('/operator?q=find-me', $headers)->assertOk()->assertSee('Other migration')->assertDontSee('Matching migration');
        $this->get('/operator?q=unmatched', $headers)->assertOk()->assertSee('No migrations found');
        $this->getJson('/operator?status=unknown', $headers)->assertUnprocessable();
        $this->getJson('/operator?q[]=invalid', $headers)->assertUnprocessable();
    }

    public function test_production_shell_does_not_show_environment_label(): void
    {
        $headers = $this->headers();
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('/operator', $headers)->assertOk()->assertDontSee('class="environment-label"', false);
    }
    public function test_operator_details_show_stages_and_keep_finished_status_after_expiry(): void
    {
        $headers = $this->headers();
        foreach (['awaiting_authorization' => 'Connection', 'awaiting_start' => 'Setup', 'preflight_running' => 'Preflight', 'preflight_failed' => 'Preflight', 'test_running' => 'Transfer & Results', 'cancel_requested' => 'Preflight'] as $status => $stage) {
            $job = TestInvitation::issue('manual', true, 'Stage review');
            DB::table('migration_requests')->where('id', $job['id'])->update(['status' => $status]);
            $response = $this->get('/operator/requests/'.$job['id'], $headers)->assertOk()
                ->assertSee('aria-label="Breadcrumb"', false)->assertSee('Migration reference');
            $document = new \DOMDocument();
            @$document->loadHTML($response->getContent());
            $current = (new \DOMXPath($document))->query('//ol[@data-migration-stages]/li[@aria-current="step"]');
            $this->assertCount(1, $current);
            $this->assertStringContainsString($stage, $current->item(0)->textContent);
            $this->get('/operator/requests/'.$job['id'])->assertForbidden();
        }
        DB::table('migration_requests')->where('id', $job['id'])->update(['status' => 'test_succeeded', 'expires_at' => now()->subDay()]);
        $this->get('/operator/requests/'.$job['id'], $headers)->assertOk()->assertSee('Migration complete')
            ->assertDontSee('This invitation has expired or been revoked.')->assertDontSee('aria-current="step"', false);
    }

    public function test_all_operator_forms_use_workspace_navigation(): void
    {
        $headers = $this->headers();
        foreach (['/operator/invitations/new', '/operator/destinations', '/operator/settings', '/operator/settings/notifications'] as $path) {
            $this->get($path, $headers)->assertOk()->assertSee('aria-label="Main navigation"', false)
                ->assertSee('Arcane Mail Migrator')->assertDontSee('recipient-brand');
        }
    }

}
