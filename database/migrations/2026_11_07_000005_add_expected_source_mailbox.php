<?php

use App\Support\SourceMailbox;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('migration_requests', function (Blueprint $table): void {
            $table->string('expected_source_email')->nullable();
        });
        foreach (DB::table('migration_requests')->where('google_oauth', true)
            ->get(['id', 'test_job_scope', 'google_authorized_email']) as $request) {
            $scope = $request->test_job_scope === null ? null : json_decode($request->test_job_scope, true, flags: JSON_THROW_ON_ERROR);
            $expected = SourceMailbox::normalize($scope['source'] ?? $request->google_authorized_email ?? SourceMailbox::default());
            DB::table('migration_requests')->where('id', $request->id)->update([
                'expected_source_email' => $expected,
                'google_authorized_email' => SourceMailbox::normalize($request->google_authorized_email),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('migration_requests', fn (Blueprint $table) => $table->dropColumn('expected_source_email'));
    }
};
