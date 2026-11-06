<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('invitation_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->string('start_policy', 12);
            $table->string('status', 32);
            $table->string('mock_provider', 12)->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_requests');
    }
};
