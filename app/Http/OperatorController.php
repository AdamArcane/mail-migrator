<?php

namespace App\Http;

use App\Support\TestInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class OperatorController
{
    public function index(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator', [
            'jobs' => DB::table('migration_requests')->where('google_oauth', true)
                ->latest('created_at')->limit(30)->get([
                    'id', 'status', 'expires_at', 'google_token_expires_at',
                    'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied',
                ]),
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ], headers: [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize($request);
        abort_unless(GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual', 409);
        $invite = TestInvitation::issue('manual', true);
        $origin = rtrim(config('app.url'), '/');

        return response()->view('operator-invite', [
            'invite' => $origin.route('invite', ['token' => $invite['token']], false),
            'embed' => $origin.route('invite.embed', ['token' => $invite['token']], false),
        ]);
    }

    public function start(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $now = now();
        $updated = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->where('status', 'awaiting_start')->where('expires_at', '>', $now)
            ->whereNotNull('google_token')->where('google_token_expires_at', '>', $now->copy()->addMinutes(5))
            ->update(['status' => 'test_requested', 'queued_at' => $now, 'updated_at' => $now]);
        abort_unless($updated === 1, 409, 'This request needs fresh Google consent or has already started.');

        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    private function authorize(Request $request): void
    {
        $operator = config('migrator.operator_login');
        abort_unless(is_string($operator) && $operator !== ''
            && hash_equals($operator, (string) $request->header('Tailscale-User-Login')), 403);
    }
}
