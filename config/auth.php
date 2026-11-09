<?php
return [
    'defaults' => ['guard' => 'web', 'passwords' => 'operators'],
    'guards' => ['web' => ['driver' => 'session', 'provider' => 'operators']],
    'providers' => ['operators' => ['driver' => 'eloquent', 'model' => App\Models\Operator::class]],
];
