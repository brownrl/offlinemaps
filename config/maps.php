<?php

return [
    'resolution' => (int) env('MAP_H3_RESOLUTION', 7),
    'freshness_years' => (int) env('MAP_TILE_FRESHNESS_YEARS', 2),
    'tile_disk' => env('MAP_TILE_DISK', env('FILESYSTEM_DISK', 'public')),
    'tile_directory' => env('MAP_TILE_DIRECTORY', 'tiles'),
    'node_binary' => env('MAP_NODE_BINARY', 'node'),
    'format_version' => 2,
    'style_version' => 2,
    'stats_reset_token' => env('MAP_STATS_RESET_TOKEN'),
    'retry_after_seconds' => 120,
    'overpass' => [
        'endpoint' => env('OVERPASS_CH_ENDPOINT', 'https://api.overpass.ch/v1/interpreter'),
        'key' => env('OVERPASS_CH_KEY'),
        'timeout_seconds' => 55,
        'user_agent' => env('OVERPASS_USER_AGENT', 'OfflineMaps/1.0 (personal cycling map service)'),
    ],
];
