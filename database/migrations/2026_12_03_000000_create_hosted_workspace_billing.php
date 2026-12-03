<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_workspace', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('invited_email')->nullable();
            $table->string('signup_hash', 64)->nullable();
            $table->timestamp('signup_expires_at')->nullable();
            $table->timestamp('registered_at')->nullable();
        });
        DB::table('hosted_workspace')->insert(['id' => 1]);

        Schema::create('hosted_credit_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->boolean('livemode');
            $table->unsignedInteger('credits');
            $table->string('stripe_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent')->nullable()->unique();
            $table->unsignedInteger('amount')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('paid_at')->nullable();
        });
        Schema::create('hosted_payment_holds', function (Blueprint $table): void {
            $table->string('stripe_payment_intent')->primary();
            $table->string('reason');
            $table->timestamp('created_at');
        });
        Schema::create('hosted_credit_usage', function (Blueprint $table): void {
            // Keep the charge when a migration record is deleted.
            $table->uuid('migration_id');
            $table->boolean('livemode');
            $table->timestamp('created_at');
            $table->primary(['migration_id', 'livemode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_credit_usage');
        Schema::dropIfExists('hosted_payment_holds');
        Schema::dropIfExists('hosted_credit_orders');
        Schema::dropIfExists('hosted_workspace');
    }
};
