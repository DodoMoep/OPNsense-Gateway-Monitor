<?php

return [
    'name' => env('APP_NAME', 'OPNsense Gateway Monitor'),
    'version' => env('APP_VERSION', trim((string) @file_get_contents(base_path('VERSION'))) ?: 'dev'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'timezone' => 'UTC', // Always UTC internally; display time zone is per user/site.
    'display_timezone' => env('APP_DISPLAY_TIMEZONE', 'Europe/Berlin'),
    'locale' => env('APP_LOCALE', 'de'),
    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),
    'faker_locale' => 'de_DE',
    'supported_locales' => ['de', 'en'],
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    'previous_keys' => [
        ...array_filter(explode(',', (string) env('APP_PREVIOUS_KEYS', ''))),
    ],
    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'cache'),
        // null = default cache store (Redis in production, array in tests).
        'store' => env('APP_MAINTENANCE_STORE'),
    ],
];
