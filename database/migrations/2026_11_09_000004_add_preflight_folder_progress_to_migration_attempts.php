<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('preflight_folder_index')->nullable();
            $table->unsignedSmallInteger('preflight_folder_slot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->dropColumn(['preflight_folder_index', 'preflight_folder_slot']);
        });
    }
};
