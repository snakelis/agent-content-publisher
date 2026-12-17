<?php

return [
    'external_execution' => env('PUBLISHER_EXTERNAL_EXECUTION', false),
    'contract_version' => 'lightweight-1',
    'lease_seconds' => 1200,
    'worker_timeout' => 180,
    'dingtalk_webhook' => env('PUBLISHER_DINGTALK_WEBHOOK'),
    'dingtalk_secret' => env('PUBLISHER_DINGTALK_SECRET'),
    'mcp_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173'))),
];
