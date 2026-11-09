<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->renameColumn('preflight_folder_index', 'current_folder_index');
            $table->renameColumn('preflight_folder_slot', 'current_folder_slot');
        });
    }

    public function down(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->renameColumn('current_folder_index', 'preflight_folder_index');
            $table->renameColumn('current_folder_slot', 'preflight_folder_slot');
        });
    }
};
