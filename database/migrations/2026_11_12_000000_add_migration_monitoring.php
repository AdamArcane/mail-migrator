<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('monitoring_hours')->nullable();
            $table->string('monitoring_status')->nullable();
            $table->timestamp('monitoring_ends_at')->nullable();
            $table->timestamp('monitoring_due_at')->nullable();
            $table->uuid('monitoring_attempt_id')->nullable();
            $table->timestamp('monitoring_checked_at')->nullable();
            $table->unsignedBigInteger('monitoring_copied')->default(0);
            $table->string('monitoring_failure')->nullable();
            $table->index(['monitoring_status', 'monitoring_due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropIndex(['monitoring_status', 'monitoring_due_at']);
            $table->dropColumn(['monitoring_hours', 'monitoring_status', 'monitoring_ends_at', 'monitoring_due_at',
                'monitoring_attempt_id', 'monitoring_checked_at', 'monitoring_copied', 'monitoring_failure']);
        });
    }
};
