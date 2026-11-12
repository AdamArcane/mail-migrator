<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_follow_up_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('retention_hours');
            $table->unsignedInteger('default_monitoring_hours');
            $table->unsignedInteger('max_monitoring_hours');
            $table->unsignedInteger('interval_minutes');
            $table->unsignedInteger('final_grace_minutes');
            $table->unsignedInteger('pass_runtime_minutes');
            $table->unsignedInteger('reconnect_minutes');
        });
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->timestamp('credentials_retained_until')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropIndex(['credentials_retained_until']);
            $table->dropColumn('credentials_retained_until');
        });
        Schema::dropIfExists('migration_follow_up_settings');
    }
};
