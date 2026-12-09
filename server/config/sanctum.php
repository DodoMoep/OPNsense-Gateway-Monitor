<?php

return [
    // API tokens only; the WebGUI uses classic session authentication.
    'stateful' => [],
    'guard' => ['web'],
    'expiration' => env('SANCTUM_TOKEN_EXPIRATION_MINUTES') ? (int) env('SANCTUM_TOKEN_EXPIRATION_MINUTES') : null,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'ogm_'),
    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],
];
