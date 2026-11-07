<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class NotificationSettings
{
    public static function get(): array
    {
        $row = DB::table('notification_settings')->where('id', 1)->first();
        if ($row === null) {
            return [
                'enabled' => false, 'host' => '', 'port' => 587, 'encryption' => 'starttls',
                'username' => '', 'smtp_password' => null, 'from_address' => '',
                'from_name' => 'Arcane Tech Mail Migrator', 'recipients' => [],
                'migration_failures' => true, 'operational_failures' => true,
                'enabled_at' => null, 'last_checked_at' => null,
            ];
        }
        $settings = (array) $row;
        $settings['recipients'] = json_decode($row->recipients ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        return $settings;
    }

    public static function configured(array $settings): bool
    {
        return ! empty($settings['host']) && ! empty($settings['from_address']) && $settings['recipients'] !== [];
    }
}
