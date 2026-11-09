<?php

namespace App\Http;

use App\Support\SupportedSourceProviders;
use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ClientMigrationController
{
    public const PROVIDERS = ['google' => 'Google', 'microsoft' => 'Microsoft'];
    public const NOTE_EDITABLE_STATUSES = ['awaiting_authorization', 'awaiting_start', 'preflight_requested',
        'preflight_running', 'preflight_ready', 'preflight_failed', 'test_failed'];

    public function invite(Request $request, string $token): RedirectResponse
    {
        $job = DB::table('migration_requests')
            ->where('invitation_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();

        abort_if($job === null, 404);

        $request->session()->regenerate(true);
        $request->session()->put('migration_id', $job->id);

        return new RedirectResponse(route('migration.status', ['id' => $job->id], false), 303);
    }

    public function status(Request $request, string $id): Response
    {
        $job = $this->authorizedJob($request, $id);
        $supportedProviders = SupportedSourceProviders::labels();
        $selectedProvider = $job->imap_profile_id ? 'imap-'.$job->imap_profile_id : $job->source_provider;
        $markdown = SourceProviderInstructions::forProviders(array_values(array_unique([
            ...array_keys($supportedProviders), $selectedProvider, $job->source_provider,
        ])));
        return response()->view('client', [
            'job' => $job,
            'progress' => \App\Support\MigrationProgress::forRequest($id),
            'providers' => self::PROVIDERS,
            'provider' => null,
            'supportedProviders' => $supportedProviders,
            'providerInstructions' => $markdown,
            'retrySource' => $job->google_oauth ? \App\Support\SourceMailbox::retrySource($id) : null,
        ]);
    }

    public function saveNote(Request $request, string $id): RedirectResponse
    {
        $job = $this->authorizedJob($request, $id);
        abort_unless($job->archived_at === null && in_array($job->status, self::NOTE_EDITABLE_STATUSES, true), 409,
            'This migration can no longer accept new notes.');
        $input = $request->validate(['recipient_note' => ['nullable', 'string', 'max:2000']]);
        $note = trim($input['recipient_note'] ?? '');
        $updated = DB::table('migration_requests')->where('id', $id)
            ->whereNull('archived_at')
            ->where('expires_at', '>', now())
            ->whereIn('status', self::NOTE_EDITABLE_STATUSES)
            ->update(['recipient_note' => $note === '' ? null : $note, 'updated_at' => now()]);
        abort_unless($updated === 1, 409, 'This migration can no longer accept new notes.');

        $request->session()->flash('recipient_notice', 'Your note was saved for the migration operator.');
        return new RedirectResponse(route('migration.status', ['id' => $id], false), 303);
    }

    public function authorizeProvider(Request $request, string $id): RedirectResponse
    {
        $job = $this->authorizedJob($request, $id);
        abort_if($job->archived_at !== null, 409, 'This migration is archived and read-only.');
        abort_unless($job->google_oauth, 409);
        $providers = array_keys(SupportedSourceProviders::labels());
        $original = \App\Support\SourceConnection::retryScope($id)['source_provider'] ?? null;
        if (is_string($original) && str_starts_with($original, 'oauth-')) {
            $providers[] = $original;
        }
        $input = $request->validate(['provider' => ['required', 'string', Rule::in($providers)]]);
        $provider = $input['provider'];
        if (str_starts_with($provider, 'oauth-')) {
            $profile = \App\Support\CustomOAuthSource::find($provider);
            abort_unless($profile !== null && ($profile->enabled || $provider === $original), 404);
            return (new CustomOAuthConsentController($profile))->start($request, $id);
        }
        return app(SupportedSourceProviders::authorizer($provider))->start($request, $id);
    }

    public function consent(Request $request, string $id, string $provider): Response
    {
        $job = $this->authorizedJob($request, $id);
        abort_unless($job->status === 'awaiting_authorization' && ! $job->google_oauth, 409);

        return response()->view('client', [
            'job' => $job,
            'providers' => self::PROVIDERS,
            'provider' => $provider,
        ]);
    }

    public function authorizeMock(Request $request, string $id, string $provider): RedirectResponse
    {
        $job = $this->authorizedJob($request, $id);
        $now = now();
        $automatic = $job->start_policy === 'automatic';

        $updated = DB::table('migration_requests')
            ->where('id', $id)->whereNull('archived_at')
            ->where('status', 'awaiting_authorization')
            ->where('google_oauth', false)
            ->where('expires_at', '>', $now)
            ->update([
                'status' => $automatic ? 'queued' : 'awaiting_start',
                'mock_provider' => $provider,
                'authorized_at' => $now,
                'queued_at' => $automatic ? $now : null,
                'updated_at' => $now,
            ]);

        abort_unless($updated === 1, 409);

        return new RedirectResponse(route('migration.status', ['id' => $id], false), 303);
    }

    private function authorizedJob(Request $request, string $id): object
    {
        abort_unless($request->session()->get('migration_id') === $id, 404);

        $job = DB::table('migration_requests')
            ->where('id', $id)
            ->where('expires_at', '>', now())
            ->select(['id', 'status', 'start_policy', 'google_oauth', 'mock_provider', 'archived_at',
                'google_authorized_email', 'expected_source_email', 'google_token_expires_at',
                'google_refresh_token_expires_at', 'source_provider', 'imap_profile_id', 'imap_host', 'imap_port', 'imap_security', 'imap_login', 'recipient_note'])
            ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')->first();

        abort_if($job === null, 404);

        return $job;
    }
}
