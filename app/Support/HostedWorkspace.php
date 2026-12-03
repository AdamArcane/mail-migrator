<?php

namespace App\Support;

use App\Models\Operator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HostedWorkspace
{
    public static function enabled(): bool
    {
        return (bool) config('hosted.enabled');
    }

    private static function workspace(): Builder
    {
        return DB::table('hosted_workspace')->where('id', 1)->whereNull('registered_at');
    }

    public static function signupOpen(): bool
    {
        return self::enabled() && self::workspace()->where('signup_expires_at', '>', now())->exists()
            && ! Operator::exists();
    }

    public static function invite(string $email): ?string
    {
        if (! self::enabled() || Operator::exists()) {
            return null;
        }

        $code = bin2hex(random_bytes(32));
        $updated = self::workspace()->update([
            'invited_email' => $email,
            'signup_hash' => hash('sha256', $code),
            'signup_expires_at' => now()->addDay(),
        ]);

        return $updated === 1 ? $code : null;
    }

    public static function register(string $email, string $code, string $password): Operator
    {
        return DB::transaction(function () use ($email, $code, $password): Operator {
            $updated = self::workspace()->where('signup_expires_at', '>', now())
                ->where('invited_email', $email)->where('signup_hash', hash('sha256', $code))
                ->update(['registered_at' => now(), 'invited_email' => null, 'signup_hash' => null, 'signup_expires_at' => null]);

            if ($updated !== 1 || Operator::exists()) {
                throw ValidationException::withMessages(['code' => 'Check your email and registration code, or request a new code.']);
            }

            $operator = new Operator;
            $operator->email = $email;
            $operator->role = 'admin';
            $operator->enabled = true;
            $operator->password = $password;
            $operator->session_version = bin2hex(random_bytes(32));
            $operator->save();

            return $operator;
        });
    }
}
