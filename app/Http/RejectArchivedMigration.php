<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RejectArchivedMigration
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->route('id');
        abort_if(! is_string($id) || DB::table('migration_requests')->where('id', $id)
            ->whereNotNull('archived_at')->exists(), 409, 'This migration is archived and read-only.');
        return $next($request);
    }
}
