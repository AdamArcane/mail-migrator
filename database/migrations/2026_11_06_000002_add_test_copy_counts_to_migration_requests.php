<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->unsignedInteger('test_messages_copied')->nullable();
            $table->unsignedInteger('test_messages_skipped')->nullable();
            $table->unsignedInteger('test_rerun_copied')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropColumn(['test_messages_copied', 'test_messages_skipped', 'test_rerun_copied']);
        });
    }
};
