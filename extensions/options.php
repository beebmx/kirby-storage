<?php

return [
    'default' => 'local',
    'disks' => [
        'local' => [
            'driver' => 'local',
        ],
    ],
    'prefix' => '/',
    'content' => [
        'disk' => null,
        'visibility' => 'public',
    ],
    'private' => [
        'disk' => null,
        'roots' => ['accounts', 'license', 'sessions'],
    ],
    'sync' => [
        'from' => null,
        'to' => null,
    ],
    'cache' => [
        'content' => true,
        'index' => true,
    ],
];
