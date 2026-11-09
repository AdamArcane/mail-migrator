<?php

namespace App\Support;
use Illuminate\Http\Request;
final class OperatorAccess
{
    public static function authorize(Request $request): void
    {
        abort_unless($request->user()?->enabled && in_array($request->user()->role, ['operator', 'admin'], true), 403);
    }
}
