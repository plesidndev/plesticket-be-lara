<?php

return [
    // Provisional distributor baseline; confirm with ONErpm before shipping.
    'audio' => ['min_sample_rate' => 44100, 'min_bit_depth' => 16, 'allowed_channels' => [2], 'min_duration_seconds' => 1],
    'release_types' => [
        'single' => ['min_tracks' => 1, 'max_tracks' => 3, 'max_track_seconds_exclusive' => 600, 'max_total_seconds_exclusive' => 1800],
        'ep' => ['min_tracks' => 4, 'max_tracks' => 6, 'long_track_min_tracks' => 1, 'long_track_max_tracks' => 3, 'long_track_min_seconds' => 600, 'max_total_seconds_exclusive' => 1800],
        'album' => ['min_tracks' => 7, 'min_total_seconds' => 1800],
    ],
    'disk' => env('CATALOG_DISK', 'catalog'),
    'max_audio_kb' => (int) env('CATALOG_MAX_AUDIO_KB', 512000),
    'max_video_kb' => (int) env('CATALOG_MAX_VIDEO_KB', 2097152),
    'max_artwork_kb' => 35840,
    // ONErpm requires square cover art of at least this many pixels per side.
    // Revenue report imports (ONErpm Details.xlsx).
    'revenue' => [
        'max_rows' => (int) env('CATALOG_REVENUE_MAX_ROWS', 100000),
        'max_file_kb' => (int) env('CATALOG_REVENUE_MAX_FILE_KB', 51200),
        'tolerance' => '0.000001',
    ],
    // Creator withdrawals (USD). The minimum can be changed in the admin console.
    'withdrawals' => [
        'default_minimum' => '100.00',
        'proof_max_kb' => 10240,
    ],
    'min_artwork_px' => (int) env('CATALOG_MIN_ARTWORK_PX', 3000),
];
