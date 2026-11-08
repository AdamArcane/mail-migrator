<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->string('kind')->default('copy');
            $table->string('preflight_binding', 64)->nullable();
            $table->string('destination_version', 64)->nullable();
            $table->timestamp('valid_until')->nullable();
        });
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->uuid('approved_preflight_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn('approved_preflight_id'));
        Schema::table('migration_attempts', fn (Blueprint $table) => $table->dropColumn(['kind', 'preflight_binding', 'destination_version', 'valid_until']));
    }
};
