<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('notification_events')->where(fn ($query) => $query
            ->where('event_key', 'like', 'operation:backup_%')->orWhere('event_key', 'like', 'operation:restore_%'))
            ->whereIn('status', ['pending', 'failed', 'sending'])->update([
                'status' => 'cancelled', 'next_attempt_at' => null, 'claimed_until' => null,
                'claim_id' => null, 'updated_at' => now(),
            ]);
        DB::table('notification_incidents')->where(fn ($query) => $query
            ->where('key', 'like', 'backup_%')->orWhere('key', 'like', 'restore_%'))->delete();
    }

    public function down(): void
    {
        // Retired alerts must not be resurrected by a rollback.
    }
};
