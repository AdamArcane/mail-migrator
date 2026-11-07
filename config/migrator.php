<?php

return [
    'start_policy' => env('MIGRATOR_START_POLICY', 'manual'),
    'operator_login' => env('MIGRATOR_OPERATOR_LOGIN'),
    'test_google_sources' => env('MIGRATOR_TEST_GOOGLE_SOURCES', ''),
    'test_destinations' => env('MIGRATOR_TEST_DESTINATIONS', '{}'),
];
