<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('oauth_settings', function (Blueprint $table): void {
            $table->string('provider')->primary();
            $table->string('client_id');
            $table->string('tenant_id')->nullable();
            $table->text('client_secret');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_settings');
    }
};
