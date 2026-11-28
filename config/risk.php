<?php

return [
    // Keep off until the risk tables have been migrated.
    'enabled' => env('RISK_ENABLED', false),
    'mmdb' => env('RISK_MMDB_PATH', storage_path('app/risk/ipinfo_lite.mmdb')),
];
