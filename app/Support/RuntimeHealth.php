<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class RuntimeHealth
{
    public static function heartbeat(string $role): void
    {
        $directory = storage_path('framework/runtime');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        touch($directory.'/'.$role.'.heartbeat');
    }

    public static function report(): array
    {
        $fresh = static function (string $role): bool {
            $file = storage_path('framework/runtime/'.$role.'.heartbeat');
            clearstatcache(true, $file);
            return is_file($file) && filemtime($file) >= time() - 180;
        };

        return [
            'dispatcher_failed' => DB::table('failed_jobs')->where('queue', 'migrations')->exists(),
            'dispatcher_disabled' => ! $fresh('scheduler') || ! $fresh('queue'),
        ];
    }
}
