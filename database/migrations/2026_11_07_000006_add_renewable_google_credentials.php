<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->uuid('google_connection_id')->nullable();
            $table->text('google_refresh_token')->nullable();
            $table->timestamp('google_refresh_token_expires_at')->nullable();
            $table->uuid('google_refresh_claim')->nullable();
            $table->timestamp('google_refresh_claim_expires_at')->nullable();
        });
        foreach (DB::table('migration_requests')->whereNotNull('google_authorized_email')->pluck('id') as $id) {
            DB::table('migration_requests')->where('id', $id)->update(['google_connection_id' => (string) Str::uuid()]);
        }
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->timestamp('hard_deadline_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->string('phase')->nullable();
            $table->text('limits')->nullable();
            $table->uuid('connection_id')->nullable();
        });
        DB::table('migration_attempts')->update(['hard_deadline_at' => DB::raw('deadline_at')]);
    }

    public function down(): void
    {
        Schema::table('migration_attempts', fn (Blueprint $table) => $table->dropColumn([
            'hard_deadline_at', 'last_heartbeat_at', 'phase', 'limits', 'connection_id',
        ]));
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn([
            'google_connection_id', 'google_refresh_token', 'google_refresh_token_expires_at',
            'google_refresh_claim', 'google_refresh_claim_expires_at',
        ]));
    }
};
