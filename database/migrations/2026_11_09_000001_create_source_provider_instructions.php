<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_provider_instructions', function (Blueprint $table): void {
            $table->string('provider', 64)->primary();
            $table->text('markdown');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_provider_instructions');
    }
};
