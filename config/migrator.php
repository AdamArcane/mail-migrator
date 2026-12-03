<?php

return [
    'worker_root' => env('ARCANE_WORKER_ROOT', storage_path('framework/worker')),
    'worker_runtime' => env('ARCANE_WORKER_RUNTIME', 'native'),
    'imap_batching' => env('ARCANE_IMAP_BATCHING', false),
    'preflight_required' => env('MIGRATOR_PREFLIGHT_REQUIRED', true),
    'start_policy' => env('MIGRATOR_START_POLICY', 'manual'),
    // Legacy migration fallback; this is not an authorization allowlist.
    'test_google_sources' => env('MIGRATOR_TEST_GOOGLE_SOURCES', ''),
    'test_destinations' => env('MIGRATOR_TEST_DESTINATIONS', '{}'),
    'worker_max_run_seconds' => env('MIGRATOR_WORKER_MAX_RUN_SECONDS', 21600),
    'worker_max_bytes' => env('MIGRATOR_WORKER_MAX_BYTES', 52428800),
];
