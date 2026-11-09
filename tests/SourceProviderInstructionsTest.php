<?php

namespace Tests;

use App\Support\SourceProviderInstructions;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class SourceProviderInstructionsTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture']);
    }

    public function test_admin_can_edit_and_preview_safe_markdown_for_google(): void
    {
        $save = '/operator/settings/source-providers/instructions/google';
        $preview = '/operator/settings/source-providers/instructions/preview';
        $this->post($save, ['instructions' => 'Private'])->assertRedirect('/operator/login');
        $this->signInOperator('operator');
        $this->post($save, ['instructions' => 'Private'])->assertForbidden();
        $this->post($preview, ['instructions' => 'Private'])->assertForbidden();

        $this->signInOperator();
        $markdown = "Create an **app password**. [Guide](https://example.com/guide)\n\n<script>alert(1)</script> [Bad](javascript:alert(1))";
        $this->post($preview, ['instructions' => $markdown])->assertOk()->assertSee('<strong>app password</strong>', false)
            ->assertSee('href="https://example.com/guide"', false)->assertDontSee('<script>', false)
            ->assertDontSee('javascript:', false);
        $this->post($save, ['instructions' => $markdown])->assertStatus(303);
        $this->assertSame($markdown, SourceProviderInstructions::get('google'));
        $this->get('/operator/settings/source-providers/oauth/google/edit')->assertOk()
            ->assertSee('Instructions (Markdown)')->assertSee('Create an **app password**.');

        $invite = TestInvitation::issue('manual', true);
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertOk()->assertSee('Before connecting Google')
            ->assertSee('<strong>app password</strong>', false)->assertDontSee('<script>', false);
        $this->signInOperator();
        $this->post($save, ['instructions' => ''])->assertStatus(303);
        $this->assertNull(SourceProviderInstructions::get('google'));
    }

    public function test_named_imap_instructions_appear_on_connection_form(): void
    {
        $id = (string) Str::uuid();
        DB::table('imap_source_profiles')->insert(['id' => $id, 'name' => 'Company Mail',
            'host' => 'imap.example.com', 'security' => 'tls', 'enabled' => true]);
        $this->signInOperator();
        $save = '/operator/settings/source-providers/instructions/imap-'.$id;
        $this->post($save, ['instructions' => "### App password\n1. Open account settings.\n2. [Create one](https://example.com/help)."])->assertStatus(303);
        $this->get('/operator/settings/source-providers/imap/'.$id.'/edit')->assertOk()->assertSee('Instructions (Markdown)');
        $invite = TestInvitation::issue('manual', true);
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertOk()->assertSee('Before connecting Company Mail');
        $response = $this->post('/migration/'.$invite['id'].'/authorize', ['provider' => 'imap-'.$id])->assertStatus(303);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('<h3>App password</h3>', false)
            ->assertSee('href="https://example.com/help"', false);
    }

    public function test_instructions_require_known_provider_and_bounded_content(): void
    {
        $this->signInOperator();
        $this->post('/operator/settings/source-providers/instructions/imap-'.Str::uuid(), ['instructions' => 'Missing'])->assertNotFound();
        $this->post('/operator/settings/source-providers/instructions/google',
            ['instructions' => str_repeat('x', SourceProviderInstructions::MAX_LENGTH + 1)])
            ->assertSessionHasErrors('instructions');
        $this->assertNull(SourceProviderInstructions::get('google'));
    }

    public function test_fallback_imap_and_custom_oauth_have_separate_instructions(): void
    {
        $id = (string) Str::uuid();
        DB::table('custom_oauth_sources')->insert([
            'id' => $id, 'name' => 'Company OAuth', 'enabled' => true,
            'issuer' => 'https://login.example.com', 'authorize_url' => 'https://login.example.com/authorize',
            'token_url' => 'https://login.example.com/token', 'userinfo_url' => 'https://login.example.com/userinfo',
            'scopes' => 'mail.read', 'client_id' => 'fixture-client',
            'client_secret' => Crypt::encryptString('fixture-secret'), 'host' => 'imap.example.com',
        ]);
        $this->signInOperator();
        $this->post('/operator/settings/source-providers/instructions/imap',
            ['instructions' => 'Enter the server details from your provider.'])->assertStatus(303);
        $this->post('/operator/settings/source-providers/instructions/oauth-'.$id,
            ['instructions' => 'Sign in with your company account.'])->assertStatus(303);
        $this->get('/operator/settings/source-providers/imap/instructions')->assertOk()
            ->assertSee('Enter the server details from your provider.');
        $this->get('/operator/settings/source-providers/custom-oauth/'.$id.'/edit')->assertOk()
            ->assertSee('Sign in with your company account.');

        $invite = TestInvitation::issue('manual', true);
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertOk()->assertSee('Before connecting Other email (IMAP)')
            ->assertSee('Before connecting Company OAuth');
    }
}
