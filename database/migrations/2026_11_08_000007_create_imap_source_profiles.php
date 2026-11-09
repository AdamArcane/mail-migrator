<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('imap_source_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('host');
            $table->string('security');
            $table->boolean('enabled')->default(true);
        });
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->uuid('imap_profile_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn('imap_profile_id'));
        Schema::dropIfExists('imap_source_profiles');
    }
};
