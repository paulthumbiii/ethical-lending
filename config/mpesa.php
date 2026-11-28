<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Safaricom Daraja Environment
    |--------------------------------------------------------------------------
    | Supported: 'sandbox', 'production'
    */
    'env' => env('MPESA_ENV', 'sandbox'),

    /*
    |--------------------------------------------------------------------------
    | API Credentials
    |--------------------------------------------------------------------------
    */
    'consumer_key'    => env('MPESA_CONSUMER_KEY', ''),
    'consumer_secret' => env('MPESA_CONSUMER_SECRET', ''),
    'passkey'         => env('MPESA_PASSKEY', 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919'),

    /*
    |--------------------------------------------------------------------------
    | Business Shortcodes & Initiator
    |--------------------------------------------------------------------------
    */
    'shortcode'           => env('MPESA_SHORTCODE', '174379'),
    'b2c_shortcode'       => env('MPESA_B2C_SHORTCODE', '600000'),
    'initiator_name'      => env('MPESA_INITIATOR_NAME', 'testapi'),
    'initiator_password'  => env('MPESA_INITIATOR_PASSWORD', ''),
    'security_credential' => env('MPESA_SECURITY_CREDENTIAL', 'testcredential'),

    /*
    |--------------------------------------------------------------------------
    | Public X.509 Certificate for Live B2C Encryption
    |--------------------------------------------------------------------------
    | Path to Safaricom's public production certificate (.cer or .crt).
    */
    'cert_path' => env('MPESA_CERT_PATH', null),

    /*
    |--------------------------------------------------------------------------
    | Callback Webhook Base URL
    |--------------------------------------------------------------------------
    | Public HTTPS URL reachable by Safaricom (e.g. ngrok tunnel in development).
    */
    'callback_base_url' => env('MPESA_CALLBACK_BASE_URL', env('APP_URL', 'http://127.0.0.1:8000')),
    'stk_callback_url'  => env('MPESA_STK_CALLBACK_URL', ''),

    /*
    |--------------------------------------------------------------------------
    | Gateway Base Endpoints
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        'sandbox'    => 'https://sandbox.safaricom.co.ke',
        'production' => 'https://api.safaricom.co.ke',
    ],

    /*
    |--------------------------------------------------------------------------
    | Token Cache Settings
    |--------------------------------------------------------------------------
    */
    'token_cache_buffer_seconds' => 120,
    'http_timeout_seconds'       => 15,
];