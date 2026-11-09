<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('custom_oauth_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->boolean('enabled')->default(false);
            foreach (['issuer', 'authorize_url', 'token_url', 'userinfo_url', 'scopes', 'client_id', 'client_secret'] as $field) {
                $table->text($field);
            }
            $table->string('host');
        });
        Schema::table('migration_requests', fn (Blueprint $table) => $table->string('oauth_subject')->nullable());
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn('oauth_subject'));
        Schema::dropIfExists('custom_oauth_sources');
    }
};
