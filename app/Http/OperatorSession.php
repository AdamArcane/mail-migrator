<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class OperatorSession
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! $user->enabled || ! in_array($user->role, ['operator', 'admin'], true)
            || ! hash_equals($user->session_version, (string) $request->session()->get('operator_session_version'))) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) { abort(401); }
            return redirect()->guest(route('login', absolute: false));
        }
        if ($request->routeIs('admin.*')) { abort_unless($user->role === 'admin', 403); }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }
}
