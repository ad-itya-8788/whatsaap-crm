<?php

// Ye file broadcasting ki Laravel configuration ke liye hai.

$publicHost = env('REVERB_HOST', 'localhost');
$publicPort = env('REVERB_PORT', 8080);
$publicScheme = env('REVERB_SCHEME', 'http');
$publishScheme = env('REVERB_PUBLISH_SCHEME', $publicScheme);

return [
    'default' => env('BROADCAST_CONNECTION', 'log'),

    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_PUBLISH_HOST', $publicHost),
                'port' => env('REVERB_PUBLISH_PORT', $publicPort),
                'scheme' => $publishScheme,
                'useTLS' => $publishScheme === 'https',
            ],
            'public' => ['host' => $publicHost, 'port' => $publicPort, 'scheme' => $publicScheme],
            'client_options' => [
                'connect_timeout' => 0.5,
                'timeout' => 0.8,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],
    ],
];
