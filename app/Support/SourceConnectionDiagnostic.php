<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class SourceConnectionDiagnostic
{
    private const REASONS = [
        'dns_unavailable' => 'The IMAP server hostname did not return a usable address.',
        'address_rejected' => 'The IMAP server resolved to an address this service cannot connect to.',
        'connection_failed' => 'The server connection failed. Check the host, port, TLS or certificate settings, and firewall.',
        'greeting_failed' => 'The server did not complete the initial IMAP greeting.',
        'starttls_failed' => 'The server did not complete the STARTTLS upgrade.',
        'login_failed' => 'The server did not complete the login check. Check the username, password or app password, and account access settings.',
        'folders_failed' => 'Login succeeded, but the server did not provide a usable folder list.',
        'unknown' => 'The connection check failed before it could identify a safe reason.',
    ];

    public static function reason(\Throwable $error): string
    {
        return match ($error->getMessage()) {
            'IMAP server is unavailable.' => 'dns_unavailable',
            'IMAP server must resolve to a public IPv4 address.' => 'address_rejected',
            'Could not connect to IMAP.' => 'connection_failed',
            'IMAP server did not complete greeting.' => 'greeting_failed',
            'IMAP STARTTLS check failed.' => 'starttls_failed',
            'IMAP login check failed.' => 'login_failed',
            'IMAP folder listing failed.' => 'folders_failed',
            default => 'unknown',
        };
    }

    public static function guidance(?string $reason): string
    {
        return self::REASONS[$reason ?? 'unknown'] ?? self::REASONS['unknown'];
    }

    public static function record(string $requestId, ?string $profileId, string $host, int $port,
        string $security, string $outcome, ?string $reason = null): void
    {
        DB::table('source_connection_events')->insert([
            'request_id' => $requestId,
            'provider' => $profileId === null ? 'imap' : 'imap-'.$profileId,
            'host' => $host, 'port' => $port, 'security' => $security,
            'outcome' => $outcome, 'reason' => $reason, 'created_at' => now(),
        ]);
    }
}
