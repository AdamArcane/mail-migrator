<?php

namespace Tests;

use App\Jobs\DispatchMigration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class LaravelWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_runtime_health_uses_laravel_heartbeats_instead_of_host_services(): void
    {
        $original = $this->app->storagePath();
        $temporary = sys_get_temp_dir().'/arcane-health-'.bin2hex(random_bytes(8));
        $this->app->useStoragePath($temporary);
        try {
            $this->assertTrue(\App\Support\RuntimeHealth::report()['dispatcher_disabled']);
            \App\Support\RuntimeHealth::heartbeat('scheduler');
            \App\Support\RuntimeHealth::heartbeat('queue');
            $this->assertSame(['dispatcher_failed' => false, 'dispatcher_disabled' => false], \App\Support\RuntimeHealth::report());
            touch($temporary.'/framework/runtime/queue.heartbeat', time() - 181);
            $this->assertTrue(\App\Support\RuntimeHealth::report()['dispatcher_disabled']);
        } finally {
            $this->app->useStoragePath($original);
            \Illuminate\Support\Facades\File::deleteDirectory($temporary);
        }
    }

    public function test_queue_failures_are_reported_without_exposing_payloads(): void
    {
        $this->artisan('migrator:queue-health')->assertExitCode(0);
        DB::table('failed_jobs')->insert([
            'uuid' => 'fixture-failure', 'connection' => 'database', 'queue' => 'migrations',
            'payload' => 'fixture-private-payload', 'exception' => 'fixture exception',
        ]);
        $this->artisan('migrator:queue-health')->doesntExpectOutputToContain('fixture-private-payload')->assertExitCode(1);
    }

    public function test_dispatch_is_unique_and_contains_no_mailbox_credentials(): void
    {
        $this->artisan('migrator:dispatch')->assertExitCode(0);
        $this->artisan('migrator:dispatch')->assertExitCode(0);
        $this->assertSame(1, DB::table('jobs')->count());
        $payload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(DispatchMigration::class, $payload['displayName']);
        $this->assertSame(1, $payload['maxTries']);
        $this->assertGreaterThan($payload['timeout'], config('queue.connections.database.retry_after'));
        $this->assertStringNotContainsString('password', $payload['data']['command']);
        $this->assertStringNotContainsString('token', $payload['data']['command']);
        $this->assertSame('migrations', DB::table('jobs')->value('queue'));
    }
}
