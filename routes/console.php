<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

Artisan::command('migrator:invite', function (): int {
    $policy = config('migrator.start_policy');

    if (! in_array($policy, ['manual', 'automatic'], true)) {
        $this->error('MIGRATOR_START_POLICY must be manual or automatic.');

        return 1;
    }

    $token = bin2hex(random_bytes(32));
    $id = (string) Str::uuid();
    $now = now();

    DB::table('migration_requests')->insert([
        'id' => $id,
        'invitation_hash' => hash('sha256', $token),
        'expires_at' => $now->copy()->addDays(7),
        'start_policy' => $policy,
        'status' => 'awaiting_authorization',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $this->line('Request: '.$id);
    $this->line(rtrim(config('app.url'), '/').route('invite', ['token' => $token], false));

    return 0;
})->purpose('Create a seven-day invitation for a test migration');

Artisan::command('migrator:start {id}', function (): int {
    $now = now();
    $updated = DB::table('migration_requests')
        ->where('id', $this->argument('id'))
        ->where('start_policy', 'manual')
        ->where('status', 'awaiting_start')
        ->where('expires_at', '>', $now)
        ->update(['status' => 'queued', 'queued_at' => $now, 'updated_at' => $now]);

    if ($updated !== 1) {
        $this->error('The request is missing, expired, or ineligible for manual start.');

        return 1;
    }

    $this->info('Mock request queued. No mailbox transfer will run.');

    return 0;
})->purpose('Queue an authorized test request under the manual policy');

Artisan::command('migrator:revoke {id}', function (): int {
    $now = now();
    $updated = DB::table('migration_requests')
        ->where('id', $this->argument('id'))
        ->where('expires_at', '>', $now)
        ->update(['expires_at' => $now, 'updated_at' => $now]);

    if ($updated !== 1) {
        $this->error('No active invitation matches that request.');

        return 1;
    }

    $this->info('Invitation and associated status access revoked.');

    return 0;
})->purpose('Revoke a test invitation and status access');
