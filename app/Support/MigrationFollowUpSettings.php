<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationFollowUpSettings
{
    public const FIELDS = [
        'retention_hours' => ['Retain mailbox access after completion (hours)', 0, 0, 8760],
        'default_monitoring_hours' => ['Suggested monitoring duration (hours)', 48, 1, 8760],
        'max_monitoring_hours' => ['Maximum monitoring duration (hours)', 168, 1, 8760],
        'interval_minutes' => ['Time between monitoring passes (minutes)', 15, 1, 1440],
        'final_grace_minutes' => ['Final check grace period (minutes)', 60, 1, 1440],
        'pass_runtime_minutes' => ['Maximum follow-up pass runtime (minutes)', 30, 1, 360],
        'reconnect_minutes' => ['Delay after a temporary connection failure (minutes)', 1, 1, 1440],
    ];

    public static function get(): array
    {
        $saved = DB::table('migration_follow_up_settings')->where('id', 1)->first();

        return array_replace(array_map(fn (array $field) => $field[1], self::FIELDS),
            array_map('intval', array_intersect_key((array) $saved, self::FIELDS)));
    }
}
