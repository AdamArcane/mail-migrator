<?php

namespace App\Http;

use App\Support\ImapEndpoint;
use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class ImapSourceProfilesController
{
    public function form(?string $id = null): View
    {
        $profile = $id === null ? null : DB::table('imap_source_profiles')->where('id', $id)->first();
        abort_if($id !== null && $profile === null, 404);

        return view('imap-profile-edit', ['profile' => $profile,
            'instructions' => $profile ? SourceProviderInstructions::get('imap-'.$profile->id) : null]);
    }

    public function save(Request $request, ?string $id = null): RedirectResponse
    {
        if ($id !== null) {
            abort_unless(DB::table('imap_source_profiles')->where('id', $id)->exists(), 404);
        }
        $name = Rule::unique('imap_source_profiles');
        if ($id !== null) {
            $name->ignore($id, 'id');
        }
        $bag = $id === null ? 'imapCreate' : 'imap'.$id;
        $input = $request->validateWithBag($bag, [
            'name' => ['required', 'string', 'max:120', $name],
            'host' => ['required', 'string', 'max:253'],
            'security' => ['required', Rule::in(['tls', 'starttls'])],
            'enabled' => ['required', 'boolean'],
        ]);
        $host = strtolower($input['host']);
        if (! ImapEndpoint::valid($host, ImapEndpoint::port($input['security']), $input['security'], 'validation')) {
            throw ValidationException::withMessages(['host' => 'Enter an IMAP server hostname such as imap.example.com.'])->errorBag($bag);
        }
        $values = ['name' => $input['name'], 'host' => $host, 'security' => $input['security'], 'enabled' => (bool) $input['enabled']];
        if ($id === null) {
            $id = (string) Str::uuid();
            DB::table('imap_source_profiles')->insert(['id' => $id] + $values);
            return redirect()->route('admin.sources.imap.edit', ['id' => $id], 303)
                ->with('operator_notice', 'IMAP provider saved. Add recipient connection instructions below.');
        } else {
            DB::table('imap_source_profiles')->where('id', $id)->update($values);
        }

        return redirect()->route('admin.sources', [], 303)->with('operator_notice', 'IMAP provider saved.');
    }
}
