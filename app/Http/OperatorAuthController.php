<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use App\Models\Operator;

final class OperatorAuthController
{
    public function form()
    {
        return response()->view('operator-login')->header('Cache-Control', 'no-store, private');
    }
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|string|email|max:254', 'password' => 'required|string|max:72']);
        $email = strtolower(trim($data['email']));
        $key = 'operator-login:'.hash('sha256', $email.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['email' => 'Too many sign-in attempts. Try again in a minute.']);
        }
        RateLimiter::hit($key, 60);
        $user = Operator::where('email', $email)->first();
        // Always verify a hash so missing accounts follow the same expensive path.
        $valid = Hash::check($data['password'], $user?->password ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (! $valid || ! $user || ! $user->enabled || ! in_array($user->role, ['operator', 'admin'], true)) {
            return back()->withErrors(['email' => 'The sign-in details could not be verified.']);
        }
        RateLimiter::clear($key);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('operator_session_version', $user->session_version);
        // Upgrade destinations saved before the HTTPS proxy was recognized.
        $intended = $request->session()->get('url.intended');
        if ($request->isSecure() && is_string($intended)
            && str_starts_with($intended, 'http://'.$request->getHttpHost().'/')) {
            $request->session()->put('url.intended', 'https://'.substr($intended, 7));
        }
        return redirect()->intended(route('operator.overview', absolute: false));
    }
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
