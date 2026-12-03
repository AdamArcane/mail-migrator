<?php

namespace App\Http;

use App\Support\HostedWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class HostedRegistrationController
{
    public function form()
    {
        abort_unless(HostedWorkspace::signupOpen(), 404);

        return response()->view('operator-register')->header('Cache-Control', 'no-store, private');
    }

    public function register(Request $request)
    {
        abort_unless(HostedWorkspace::signupOpen(), 404);

        $input = $request->validate([
            'email' => 'required|email|max:254',
            'code' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => ['required', 'string', 'confirmed', 'min:15', function ($attribute, $value, $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of at most 72 bytes without null characters.');
                }
            }],
        ]);
        $operator = HostedWorkspace::register(strtolower($input['email']), $input['code'], $input['password']);
        Auth::login($operator);
        $request->session()->regenerate();
        $request->session()->put('operator_session_version', $operator->session_version);

        return redirect()->route('operator.overview');
    }
}
