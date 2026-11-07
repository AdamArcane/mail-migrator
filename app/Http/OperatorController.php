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
                    'id', 'name', 'status', 'expires_at', 'google_token_expires_at', 'google_authorized_email',
                    'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'test_failure_reason',
                ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')->get(),
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
        ]);
    }

    public function setup(Request $request, string $id): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->first([
                'id', 'name', 'status', 'start_policy', 'expires_at', 'google_authorized_email',
                'google_token_expires_at', 'test_job_scope', 'test_failure_reason',
                'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied',
            ]);
        abort_if($job === null, 404);

        return response()->view('operator-setup', [
            'job' => $job,
            'scope' => TestJobScope::decode($job->test_job_scope),
            'active' => \Illuminate\Support\Carbon::parse($job->expires_at)->isFuture(),
            'fresh' => $job->google_authorized_email && $job->google_token_expires_at
                && \Illuminate\Support\Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5)),
            'enabled' => config('migrator.start_policy') === 'manual' && $job->start_policy === 'manual',
            'sourceApproved' => in_array($job->google_authorized_email, TestJobScope::sources(), true),
            'destinations' => TestJobScope::destinations(),
            'folders' => TestJobScope::folders(),
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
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
        $source = $eligible->value('google_authorized_email');
        abort_unless($source !== null, 409, 'This request needs fresh Google consent or has already started.');
        abort_unless(in_array($source, TestJobScope::sources(), true), 409, 'This Google mailbox is no longer approved.');

        $destinations = TestJobScope::destinations();
        $input = $request->validate([
            'destination' => ['required', 'string', Rule::in(array_keys($destinations))],
            'folders' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'folders.*' => ['required', 'string', 'distinct:strict', Rule::in(TestJobScope::folders())],
        ]);
        $scope = [
            'source' => $source,
            'destination' => $input['destination'],
            'destination_host' => $destinations[$input['destination']],
            'folders' => $input['folders'],
        ];
        $updated = $eligible->where('google_authorized_email', $source)->update([
            'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
            'status' => 'test_requested',
            'queued_at' => $now,
            'updated_at' => $now,
        ]);
        abort_unless($updated === 1, 409, 'This request needs fresh Google consent or has already started.');
        $request->session()->flash('operator_notice', 'Migration queued. The worker will pick it up shortly.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function requestFreshAuthorization(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual', 409);

        $now = now();
        $updated = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->where('status', 'test_failed')->where('expires_at', '>', $now)
            ->update([
                'status' => 'awaiting_authorization',
                'authorized_at' => null,
                'google_authorized_email' => null,
                'queued_at' => null,
                'google_state_hash' => null,
                'google_token' => null,
                'google_token_expires_at' => null,
                'test_failure_reason' => null,
                'test_messages_copied' => null,
                'test_messages_skipped' => null,
                'test_rerun_copied' => null,
                'updated_at' => $now,
            ]);
        abort_unless($updated === 1, 409);
        $request->session()->flash('operator_notice', 'The invitation is ready for fresh Google authorization. Use the existing link, then start the migration manually.');

        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    private function authorize(Request $request): void
    {
        $operator = config('migrator.operator_login');
        abort_unless(is_string($operator) && $operator !== ''
            && hash_equals($operator, (string) $request->header('Tailscale-User-Login')), 403);
    }
}
