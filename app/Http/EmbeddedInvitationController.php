<?php

namespace App\Http;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class EmbeddedInvitationController
{
    public function __invoke(string $token): Response
    {
        $job = DB::table('migration_requests')->where('invitation_hash', hash('sha256', $token))
            ->where('google_oauth', true)->where('expires_at', '>', now())
            ->select(['id', 'status', 'archived_at', 'google_token_expires_at', 'google_authorized_email', 'expected_source_email', 'google_refresh_token_expires_at', 'source_provider', 'imap_profile_id', 'imap_host', 'imap_port', 'imap_security', 'imap_login'])
            ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')->first();
        abort_if($job === null, 404);

        return response()->view('embed', [
            'job' => $job,
            'progress' => \App\Support\MigrationProgress::forRequest($job->id),
            'refresh' => route('invite.embed', ['token' => $token], false),
            'invite' => route('invite', ['token' => $token], false),
        ], headers: [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://portal.arcanetechct.com",
        ]);
    }
}
