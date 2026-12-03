<?php

$addresses = array_map(trim(...), explode(',', (string) env('MIGRATOR_TRUSTED_PROXIES', '')));

return [
    'proxies' => [
        '127.0.0.1',
        '::1',
        ...array_filter($addresses, fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false),
    ],
];
