<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->default(587);
            $table->string('encryption')->default('starttls');
            $table->string('username')->nullable();
            $table->text('smtp_password')->nullable();
            $table->string('from_address')->nullable();
            $table->string('from_name')->nullable();
            $table->text('recipients')->nullable();
            $table->boolean('migration_failures')->default(true);
            $table->boolean('operational_failures')->default(true);
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_test_attempt_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('event_key')->unique();
            $table->string('category');
            $table->string('subject');
            $table->text('body');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_until')->nullable();
            $table->uuid('claim_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_incidents', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->boolean('active');
            $table->unsignedInteger('episode');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_incidents');
        Schema::dropIfExists('notification_events');
        Schema::dropIfExists('notification_settings');
    }
};
