<?php

namespace App\Http;

use App\Support\RuntimeHealth;
use Illuminate\Http\JsonResponse;

final class MigrationReadinessController
{
    public function __invoke(): JsonResponse
    {
        try {
            $health = RuntimeHealth::report();
            $ready = ! $health['dispatcher_failed'] && ! $health['dispatcher_disabled'];
        } catch (\PDOException) {
            $ready = false;
        }

        return response()->json(
            ['status' => $ready ? 'ready' : 'unavailable'],
            $ready ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }
}
