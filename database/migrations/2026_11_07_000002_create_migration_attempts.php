<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->index();
            $table->text('scope')->nullable();
            $table->string('status');
            $table->timestamp('started_at');
            $table->timestamp('deadline_at')->index();
            $table->timestamp('finished_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedInteger('copied')->nullable();
            $table->unsignedInteger('skipped')->nullable();
            $table->unsignedInteger('rerun_copied')->nullable();
        });
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->uuid('active_attempt_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn('active_attempt_id'));
        Schema::dropIfExists('migration_attempts');
    }
};
