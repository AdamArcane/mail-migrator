<?php

namespace App\Support;

use App\Models\Operator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OperatorAccounts
{
    public static function resetPassword(int $id, string $password): Operator
    {
        return DB::transaction(function () use ($id, $password): Operator {
            $user = Operator::whereKey($id)->lockForUpdate()->firstOrFail();
            $user->password = $password;
            $user->session_version = bin2hex(random_bytes(32));
            $user->save();
            return $user;
        });
    }

    public static function update(int $id, string $role, bool $enabled): Operator
    {
        return DB::transaction(function () use ($id, $role, $enabled): Operator {
            // Lock administrators in a consistent order before checking the last-admin rule.
            $admins = Operator::where('role', 'admin')->where('enabled', true)->orderBy('id')->lockForUpdate()->get();
            $user = Operator::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($user->enabled && $user->role === 'admin' && (! $enabled || $role !== 'admin') && $admins->count() <= 1) {
                throw ValidationException::withMessages(['role' => 'Cannot disable or demote the last enabled administrator.']);
            }
            if ($user->role !== $role || $user->enabled !== $enabled) {
                $user->role = $role;
                $user->enabled = $enabled;
                $user->session_version = bin2hex(random_bytes(32));
                $user->save();
            }
            return $user;
        });
    }
}
