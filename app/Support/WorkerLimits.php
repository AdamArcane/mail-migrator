<?php

namespace App\Support;

use Illuminate\Support\Carbon;

final class WorkerLimits
{
    public const LEASE_SECONDS = 180;

    public static function forRequest(object $request): array
    {
        $maxSeconds = filter_var(config('migrator.worker_max_run_seconds', 21600), FILTER_VALIDATE_INT);
        $maxBytes = filter_var(config('migrator.worker_max_bytes', 52428800), FILTER_VALIDATE_INT);
        if ($maxSeconds === false || $maxSeconds < 300 || $maxSeconds > 21600
            || $maxBytes === false || $maxBytes < 1 || $maxBytes > 1099511627776) {
            throw new \RuntimeException('Invalid worker execution limits.');
        }
        $renewable = (bool) ($request->google_oauth ?? false) && SourceConnection::canRefresh($request);
        if (! $renewable && ! (SourceConnection::isImap($request) && SourceConnection::usable($request))) {
            $maxSeconds = min($maxSeconds, 900);
            if (! empty($request->google_token_expires_at)) {
                $maxSeconds = max(1, min($maxSeconds, (int) now()->diffInSeconds(Carbon::parse($request->google_token_expires_at), false) - 60));
            }
        }
        $limits = ['max_seconds' => $maxSeconds, 'max_bytes' => $maxBytes, 'renewable' => $renewable];
        $destination = MailboxConnection::find($request->destination_mailbox_id ?? null);
        if ($destination !== null) {
            $limits['destination_renewable'] = GoogleCredentials::canRefresh($destination);
            if (! $limits['destination_renewable']) {
                $remaining = (int) now()->diffInSeconds(Carbon::parse($destination->google_token_expires_at), false) - 60;
                $limits['max_seconds'] = max(1, min($maxSeconds, 900, $remaining));
            }
        }

        return $limits;
    }
}
