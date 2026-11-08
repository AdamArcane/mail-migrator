<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->string('source_provider')->default('google');
            $table->string('imap_host')->nullable();
            $table->unsignedSmallInteger('imap_port')->nullable();
            $table->string('imap_security')->nullable();
            $table->string('imap_login')->nullable();
            $table->text('imap_password')->nullable();
            $table->string('imap_state_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn([
            'source_provider', 'imap_host', 'imap_port', 'imap_security', 'imap_login', 'imap_password', 'imap_state_hash',
        ]));
    }
};
