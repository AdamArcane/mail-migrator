<?php

namespace App\Http;

use App\Support\TestInvitation;
use App\Support\TestJobScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class OperatorController
{
    private const POLICY = "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function index(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator', [
            'jobs' => DB::table('migration_requests')->where('google_oauth', true)
                ->latest('created_at')->limit(30)->select([
                    'id', 'name', 'status', 'expires_at', 'google_token_expires_at',
                    'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied',
                ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')->get(),
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
        ]);
    }

    public function newInvitation(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator-create', [
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual', 409);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'provider' => ['required', 'string', Rule::in(['google'])],
        ]);
        $invite = TestInvitation::issue('manual', $input['provider'] === 'google', $input['name']);

        return new RedirectResponse(route('operator.links', ['id' => $invite['id']], false), 303);
    }

    public function links(Request $request, string $id): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('expires_at', '>', now())->whereNotNull('operator_invitation_token')
            ->first(['name', 'operator_invitation_token']);
        abort_if($job === null, 404);
        $token = Crypt::decryptString($job->operator_invitation_token);
        $origin = rtrim(config('app.url'), '/');

        return response()->view('operator-invite', [
            'name' => $job->name,
            'invite' => $origin.route('invite', ['token' => $token], false),
            'embed' => $origin.route('invite.embed', ['token' => $token], false),
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
        ]);
    }

    public function start(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $now = now();
        $eligible = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->where('status', 'awaiting_start')->where('expires_at', '>', $now)
            ->whereNotNull('google_token')->where('google_token_expires_at', '>', $now->copy()->addMinutes(5));
        $scope = TestJobScope::decode($eligible->value('test_job_scope'));
        abort_if($scope !== null && ! TestJobScope::approved($scope), 409, 'This mailbox or folder is no longer approved.');
        $updated = $eligible->update(['status' => 'test_requested', 'queued_at' => $now, 'updated_at' => $now]);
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
