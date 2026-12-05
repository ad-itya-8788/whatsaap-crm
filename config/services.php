<?php

// Ye file services ki Laravel configuration ke liye hai.

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'api_key' => [
        'rate_limit_per_minute' => (int) env('API_KEY_RATE_LIMIT_PER_MINUTE', 120),
    ],

    'enquiry_test' => [
        'api_key' => env('ENQUIRY_TEST_API_KEY'),
        'rate_limits' => [
            'per_phone_hour' => (int) env('ENQUIRY_TEST_PER_PHONE_PER_HOUR', 20),
            'per_ip_minute' => (int) env('ENQUIRY_TEST_PER_IP_PER_MINUTE', 60),
            'global_per_minute' => (int) env('ENQUIRY_TEST_GLOBAL_PER_MINUTE', 1200),
            'read_per_ip_minute' => (int) env('ENQUIRY_TEST_READ_PER_IP_PER_MINUTE', 120),
            'read_global_per_minute' => (int) env('ENQUIRY_TEST_READ_GLOBAL_PER_MINUTE', 2400),
        ],
    ],

    'whatsapp' => [
        'host' => env('WHATSAPP_BASE_HOST', 'graph.facebook.com'),
        'api_version' => env('META_GRAPH_API_VERSION') ?: env('WHATSAPP_API_VERSION', 'v27.0'),
        'verify_token' => env('META_WEBHOOK_VERIFY_TOKEN') ?: env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('META_APP_SECRET') ?: env('WHATSAPP_APP_SECRET'),
        'app_id' => env('META_APP_ID'),
        'embedded_signup_config_id' => env('META_EMBEDDED_SIGNUP_CONFIG_ID'),
        'business_id' => env('META_BUSINESS_ID'),
    ],

];
