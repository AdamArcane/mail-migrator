<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->boolean('google_oauth')->default(false);
            $table->string('google_state_hash', 64)->nullable();
            $table->text('google_token')->nullable();
            $table->timestamp('google_token_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropColumn(['google_oauth', 'google_state_hash', 'google_token', 'google_token_expires_at']);
        });
    }
};
