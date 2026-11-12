<?php

namespace App\Support;

final class OperatorPreferences
{
    public const DATE_FORMATS = [
        'iso' => 'Y-m-d',
        'month-first' => 'm/d/Y',
        'day-first' => 'd/m/Y',
        'written' => 'j M Y',
    ];

    public const TIME_FORMATS = [
        '24-hour' => 'H:i:s',
        '12-hour' => 'g:i:s A',
    ];

    public const THEMES = [
        'system' => 'System',
        'light' => 'Light',
        'dark' => 'Dark',
    ];

    public const DEFAULTS = [
        'date_format' => 'iso',
        'time_format' => '24-hour',
        'timezone' => 'UTC',
        'theme' => 'system',
    ];
}
