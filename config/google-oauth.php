<?php

return [
    'client_id' => env('MIGRATOR_GOOGLE_CLIENT_ID'),
    'client_secret' => env('MIGRATOR_GOOGLE_CLIENT_SECRET'),
    // Used only by historical data migrations, not account authorization.
    'test_email' => env('MIGRATOR_GOOGLE_TEST_EMAIL'),
];
