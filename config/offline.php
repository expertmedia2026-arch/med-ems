<?php

return [
    'is_local_server' => env('IS_LOCAL_SERVER', false),
    'hospital_id' => env('HOSPITAL_ID'),
    'server_url' => env('SYNC_SERVER_URL'),
    'sync_token' => env('SYNC_TOKEN'),
    'sync_timeout' => env('SYNC_TIMEOUT', 15),
];
