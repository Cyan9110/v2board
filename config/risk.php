<?php

$mmdb = storage_path('app/risk/ipinfo_lite.mmdb');

return [
    // Keep off until the risk tables have been migrated.
    'enabled' => env('RISK_ENABLED', false),
    'mmdb' => env('RISK_MMDB_PATH', is_file($mmdb) ? $mmdb : base_path('ip-service/ipinfo_lite.mmdb')),
    'legacy_redis_username' => env('RISK_LEGACY_REDIS_USERNAME'),
    'legacy_redis_password' => env('RISK_LEGACY_REDIS_PASSWORD'),
];
