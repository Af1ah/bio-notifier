<?php

return [
    'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Kolkata'),
    'gateway_connection_id' => env('ATTENDANCE_GATEWAY_CONNECTION_ID'),
    'interval_binary' => env('ATTENDANCE_INTERVAL_BINARY'),
    'nightly_time' => env('ATTENDANCE_NIGHTLY_TIME', '02:00'),
];
