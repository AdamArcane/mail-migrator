<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        $presets = [
            'AOL Mail' => 'imap.aol.com',
            'Apple iCloud Mail' => 'imap.mail.me.com',
            'Fastmail' => 'imap.fastmail.com',
            'Yahoo Mail' => 'imap.mail.yahoo.com',
        ];

        foreach ($presets as $name => $host) {
            $existing = DB::table('imap_source_profiles')
                ->whereRaw('LOWER(name) = ?', [strtolower($name)])
                ->orWhere(fn ($query) => $query->where('host', $host)->where('security', 'tls'))
                ->exists();
            if (! $existing) {
                DB::table('imap_source_profiles')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $name,
                    'host' => $host,
                    'security' => 'tls',
                    'enabled' => true,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Preserve presets that administrators have edited or recipients have used.
    }
};
