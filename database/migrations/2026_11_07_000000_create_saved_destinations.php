<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_destinations', function (Blueprint $table): void {
            $table->id();
            $table->string('login');
            $table->string('host');
            $table->text('encrypted_password');
            $table->unique(['login', 'host']);
        });

        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->text('destination_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropColumn('destination_password');
        });

        Schema::dropIfExists('saved_destinations');
    }
};
