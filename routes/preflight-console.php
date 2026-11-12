<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('migrator:queued-mode {id}', function (): int {
    $status = DB::table('migration_requests')->where('id', $this->argument('id'))
        ->where('google_oauth', true)->where('start_policy', 'manual')->whereNull('archived_at')->where('expires_at', '>', now())->value('status');
    if (\App\Support\MigrationMonitoring::due()->where('id', $this->argument('id'))->exists()) {
        $this->line('monitor');
        return 0;
    }
    if ($status === 'test_succeeded' || \App\Support\MigrationMonitoring::requests()->where('id', $this->argument('id'))->exists()) {
        return 0;
    }
    if (! in_array($status, ['test_requested', 'preflight_requested', 'verify_requested'], true)) {
        return 1;
    }
    $this->line(match ($status) {
        'preflight_requested' => 'preflight',
        'verify_requested' => 'verify',
        default => 'copy',
    });
    return 0;
});

// Only the host dispatcher, under its exclusive worker lock after cleanup, calls this.
Artisan::command('migrator:cancel-cleanup', function (): void {
    $this->info('Confirmed '.\App\Support\MigrationCancellation::confirmAllStopped().' stopped cancellation(s).');
    $this->info('Confirmed '.\App\Support\MigrationPause::confirmAllStopped().' stopped pause(s).');
})->purpose('Acknowledge pending stops after host worker and secret cleanup');
