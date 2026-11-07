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
            ->first(['status', 'google_token_expires_at', 'google_authorized_email', 'expected_source_email']);
        abort_if($job === null, 404);

        return response()->view('embed', [
            'job' => $job,
            'refresh' => route('invite.embed', ['token' => $token], false),
            'invite' => route('invite', ['token' => $token], false),
        ], headers: [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://portal.arcanetechct.com",
        ]);
    }
}
