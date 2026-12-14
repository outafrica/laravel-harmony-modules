<?php

$environment = [
    'APP_ENV' => env('APP_ENV'),
    'APP_KEY' => env('APP_KEY'),
    'APP_NAME' => 'Companion',
    'DATABASE_URL' => env('COMPANION_DATABASE_URL'),
];

return [
    'rust' => ['command' => [env('E2E_RUST')], 'path' => sys_get_temp_dir(), 'environment' => $environment],
    'go' => ['command' => [env('E2E_GO')], 'path' => sys_get_temp_dir(), 'environment' => $environment],
];
