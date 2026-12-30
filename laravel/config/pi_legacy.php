<?php
return [
    // Local loopback backend enabled after R3B7 authenticated acceptance.
    'enabled' => env('PI_LEGACY_NATIVE_ENABLED',true),
    'database_path' => env('PI_LEGACY_DATABASE',storage_path('app/pi-legacy-native/candidate.sqlite')),
    'data_root' => env('PI_LEGACY_NATIVE_DATA_ROOT',storage_path('app/pi-legacy-native/data')),
    'ai_provider' => env('PI_LEGACY_AI_PROVIDER','NO_AI'),
];
