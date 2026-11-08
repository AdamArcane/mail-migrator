<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationRetry
{
    public static function scope(string $id): ?array
    {
        $attempt = DB::table('migration_attempts')->where('request_id', $id)
            ->where('kind', 'copy')->whereNotNull('scope')->orderByDesc('started_at')->orderByDesc('id')->first(['scope']);
        return $attempt === null ? null : TestJobScope::decode($attempt->scope);
    }
}
