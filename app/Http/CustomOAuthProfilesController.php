<?php

namespace App\Http;

use App\Support\CustomOAuthSource;
use App\Support\ImapEndpoint;
use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CustomOAuthProfilesController
{
    public function form(?string $id = null): View
    {
        $profile = $id === null ? null : $this->profile($id);
        return view('custom-oauth-edit', ['profile' => $profile,
            'instructions' => $profile ? SourceProviderInstructions::get('oauth-'.$profile->id) : null]);
    }

    public function save(Request $request, ?string $id = null): RedirectResponse
    {
        if ($id !== null) {
            $this->profile($id);
        }
        $name = Rule::unique('custom_oauth_sources');
        if ($id !== null) {
            $name->ignore($id, 'id');
        }
        $rules = ['name' => ['required', 'string', 'max:120', $name], 'enabled' => ['required', 'boolean']];
        if ($id === null) {
            $urlRule = function ($attribute, string $value, $fail): void {
                if (! CustomOAuthSource::validUrl($value)) {
                    $fail('Enter a public HTTPS URL without a query or fragment.');
                }
            };
            $rules += array_fill_keys(['issuer', 'authorize_url', 'token_url', 'userinfo_url'], ['bail', 'required', 'string', 'max:2048', $urlRule]) + [
                'host' => ['bail', 'required', 'string', function ($attribute, string $value, $fail): void {
                    if (! ImapEndpoint::valid(strtolower($value), 993, 'tls', 'validation')) {
                        $fail('Enter an IMAP server hostname.');
                    }
                }],
                'client_id' => ['required', 'string', 'max:255', 'regex:/^\S+$/D'],
                'scopes' => ['required', 'string', 'max:1024', 'regex:/^[\x21\x23-\x5b\x5d-\x7e]+(?: [\x21\x23-\x5b\x5d-\x7e]+)*$/D'],
            ];
        }
        $rules['oauth_client_secret'] = [$id === null ? 'required' : 'nullable', 'string', 'max:4096', 'regex:/^\S+$/D'];
        $data = $request->validate($rules);
        if (isset($data['oauth_client_secret'])) {
            $data['client_secret'] = Crypt::encryptString($data['oauth_client_secret']);
        }
        unset($data['oauth_client_secret']);
        if ($id !== null && isset($data['client_secret']) && DB::table('migration_requests')
            ->where('source_provider', CustomOAuthSource::PREFIX.$id)
            ->whereIn('status', ['test_requested', 'test_running', 'preflight_requested', 'preflight_running', 'verify_requested', 'verify_running', 'cancel_requested'])->exists()) {
            throw ValidationException::withMessages(['oauth_client_secret' => 'Wait for this provider’s queued or running migrations to finish before changing its secret.']);
        }
        if ($id === null) {
            $data['host'] = strtolower($data['host']);
            $id = (string) Str::uuid();
            DB::table('custom_oauth_sources')->insert(['id' => $id] + $data);
        } else {
            DB::table('custom_oauth_sources')->where('id', $id)->update($data);
        }

        return redirect()->route('admin.sources.custom-oauth.edit', ['id' => $id], 303)->with('operator_notice', 'OAuth provider saved.');
    }

    private function profile(string $id): object
    {
        $profile = DB::table('custom_oauth_sources')->where('id', $id)->first();
        abort_if($profile === null, 404);
        unset($profile->client_secret);
        return $profile;
    }
}
