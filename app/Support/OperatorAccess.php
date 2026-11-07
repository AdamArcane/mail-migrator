<?php

namespace App\Support;

use Illuminate\Http\Request;

final class OperatorAccess
{
    public static function authorize(Request $request): void
    {
        $operator = config('migrator.operator_login');
        abort_unless(is_string($operator) && $operator !== ''
            && hash_equals($operator, (string) $request->header('Tailscale-User-Login')), 403);
    }
}
