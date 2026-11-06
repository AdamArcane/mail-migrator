<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TestInvitation
{
    public static function issue(string $policy, bool $google): array
    {
        $token = bin2hex(random_bytes(32));
        $id = (string) Str::uuid();
        $now = now();

        DB::table('migration_requests')->insert([
            'id' => $id,
            'invitation_hash' => hash('sha256', $token),
            'expires_at' => $now->copy()->addDays(7),
            'start_policy' => $policy,
            'google_oauth' => $google,
            'status' => 'awaiting_authorization',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['id' => $id, 'token' => $token];
    }
}
