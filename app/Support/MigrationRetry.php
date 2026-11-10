<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationRetry
{
    public static function scope(string $id): ?array
    {
        return TestJobScope::decode(self::attempt($id)?->scope);
    }

    public static function attempt(string $id): ?object
    {
        return DB::table('migration_attempts')->where('request_id', $id)
            ->where('kind', 'copy')->whereNotNull('scope')->orderByDesc('started_at')->orderByDesc('id')->first();
    }
}
