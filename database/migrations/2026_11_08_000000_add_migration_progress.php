<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('messages_total')->nullable();
            $table->unsignedBigInteger('messages_copied_progress')->default(0);
            $table->timestamp('progress_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_attempts', fn (Blueprint $table) => $table->dropColumn([
            'messages_total', 'messages_copied_progress', 'progress_updated_at',
        ]));
    }
};
