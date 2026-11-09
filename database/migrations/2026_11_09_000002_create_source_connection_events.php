<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_connection_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->index();
            $table->string('provider', 64);
            $table->string('host', 253);
            $table->unsignedSmallInteger('port');
            $table->string('security', 12);
            $table->string('outcome', 24);
            $table->string('reason', 40)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_connection_events');
    }
};
