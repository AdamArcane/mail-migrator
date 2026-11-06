<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->string('name', 120)->nullable();
            $table->text('operator_invitation_token')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropColumn(['name', 'operator_invitation_token']);
        });
    }
};
