<?php

namespace App\Http;

use App\Support\OAuthSettings;
use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class OAuthSettingsController
{
    private const PROVIDERS = ['google' => 'Google', 'microsoft' => 'Microsoft 365 / Exchange Online'];

    public function index(): View
    {
        $providers = [];
        foreach (self::PROVIDERS as $provider => $label) {
            $providers[$provider] = $this->settings($provider);
        }
        return view('source-providers', [
            'providers' => $providers,
            'customOAuthProfiles' => DB::table('custom_oauth_sources')->orderBy('name')->get(['id', 'name', 'host', 'enabled']),
            'customOAuthAvailable' => CustomOAuthConsentController::enabled(),
            'imapProfiles' => DB::table('imap_source_profiles')->orderBy('name')->paginate(20),
            'imapAvailable' => ImapSourceController::enabled(),
        ]);
    }

    public function edit(string $provider): View
    {
        return view('oauth-provider-edit', ['provider' => $provider, 'settings' => $this->settings($provider),
            'instructions' => SourceProviderInstructions::get($provider)]);
    }

    private function settings(string $provider): array
    {
        $saved = OAuthSettings::saved($provider);
        return [
            'label' => self::PROVIDERS[$provider],
            'client_id' => $saved?->client_id ?? config($provider.'-oauth.client_id'),
            'tenant_id' => $saved?->tenant_id ?? config($provider.'-oauth.tenant_id'),
            'saved' => $saved !== null,
            'environment_secret' => filled(config($provider.'-oauth.client_secret')),
            'callback' => rtrim(config('app.url'), '/').route($provider.'.callback', absolute: false),
            'available' => $provider === 'google' ? GoogleConsentController::enabled() : MicrosoftConsentController::enabled(),
        ];
    }

    public function save(Request $request, string $provider): RedirectResponse
    {
        $data = $request->validateWithBag($provider, [
            'client_id' => $provider === 'google'
                ? ['required', 'string', 'max:255', 'regex:/^[a-z0-9-]+\.apps\.googleusercontent\.com$/D']
                : ['required', 'string', 'uuid'],
            'tenant_id' => $provider === 'microsoft' ? ['required', 'string', 'uuid'] : ['prohibited'],
            'oauth_client_secret' => ['nullable', 'string', 'max:4096', 'regex:/^\S+$/D'],
        ]);
        $client = strtolower($data['client_id']);
        $tenant = isset($data['tenant_id']) ? strtolower($data['tenant_id']) : null;
        $secret = $data['oauth_client_secret'] ?? null;

        DB::transaction(function () use ($provider, $client, $tenant, $secret): void {
            $saved = OAuthSettings::saved($provider);
            if ($secret === null) {
                if ($saved === null || $saved->client_id !== $client || $saved->tenant_id !== $tenant) {
                    throw ValidationException::withMessages(['oauth_client_secret' => 'Enter the client secret when saving a new client or tenant.'])->errorBag($provider);
                }
                return;
            }
            if (DB::table('migration_requests')->where('source_provider', $provider)
                ->whereIn('status', ['test_requested', 'test_running', 'preflight_requested', 'preflight_running', 'verify_requested', 'verify_running', 'cancel_requested'])->exists()) {
                throw ValidationException::withMessages(['client_id' => 'Wait for this provider’s queued or running migrations to finish before changing OAuth settings.'])->errorBag($provider);
            }
            DB::table('oauth_settings')->upsert([[
                'provider' => $provider, 'client_id' => $client, 'tenant_id' => $tenant,
                'client_secret' => Crypt::encryptString($secret),
            ]], ['provider'], ['client_id', 'tenant_id', 'client_secret']);
        });

        return redirect()->route('admin.sources', [], 303)->with('operator_notice', self::PROVIDERS[$provider].' settings saved.');
    }
}
