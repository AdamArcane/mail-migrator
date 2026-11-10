<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider');
            $table->string('host');
            $table->string('login');
            $table->string('security');
            $table->string('subject')->nullable();
            $table->text('encrypted_password')->nullable();
            $table->text('google_token')->nullable();
            $table->timestamp('google_token_expires_at')->nullable();
            $table->text('google_refresh_token')->nullable();
            $table->timestamp('google_refresh_token_expires_at')->nullable();
            $table->uuid('google_refresh_claim')->nullable();
            $table->timestamp('google_refresh_claim_expires_at')->nullable();
            $table->timestamps();
        });

        Schema::table('saved_destinations', function (Blueprint $table): void {
            $table->dropUnique(['login', 'host']);
            $table->string('provider')->default('imap');
            $table->string('security')->default('tls');
            $table->uuid('connection_id')->nullable();
            $table->text('encrypted_password')->nullable()->change();
            $table->unique(['login', 'host', 'provider', 'security']);
        });

        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->boolean('operator_source')->default(false);
            $table->uuid('source_mailbox_id')->nullable();
            $table->uuid('destination_mailbox_id')->nullable();
            $table->uuid('destination_draft_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn([
            'operator_source', 'source_mailbox_id', 'destination_mailbox_id', 'destination_draft_id',
        ]));
        DB::table('saved_destinations')->where('provider', '!=', 'imap')->orWhere('security', '!=', 'tls')->delete();
        Schema::table('saved_destinations', function (Blueprint $table): void {
            $table->dropUnique(['login', 'host', 'provider', 'security']);
            $table->dropColumn(['provider', 'security', 'connection_id']);
            $table->text('encrypted_password')->change();
            $table->unique(['login', 'host']);
        });
        Schema::dropIfExists('mailbox_connections');
    }
};
