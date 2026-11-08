<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->timestamp('cancel_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn(['cancel_requested_at', 'cancelled_at']));
        Schema::table('migration_attempts', fn (Blueprint $table) => $table->dropColumn('cancel_requested_at'));
    }
};
