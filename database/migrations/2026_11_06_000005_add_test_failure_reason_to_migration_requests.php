<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->string('test_failure_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->dropColumn('test_failure_reason');
        });
    }
};
