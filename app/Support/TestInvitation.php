<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TestInvitation
{
    public static function issue(string $policy, bool $google, ?string $name = null, ?array $scope = null): array
    {
        $token = bin2hex(random_bytes(32));
        $id = (string) Str::uuid();
        $now = now();

        DB::table('migration_requests')->insert([
            'id' => $id,
            'invitation_hash' => hash('sha256', $token),
            'name' => $name,
            'expected_source_email' => null,
            'test_job_scope' => $scope === null ? null : json_encode($scope, JSON_THROW_ON_ERROR),
            'operator_invitation_token' => $name === null ? null : Crypt::encryptString($token),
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
