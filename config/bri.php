<?php

return [
    'base_url' => env('BRI_BASE_URL', 'https://sandbox.partner.api.bri.co.id'),
    'client_id' => env('BRI_CLIENT_ID'),
    'client_secret' => env('BRI_CLIENT_SECRET'),
    'private_key_path' => env('BRI_PRIVATE_KEY_PATH'),
    'partner_id' => env('BRI_PARTNER_ID'),
    'channel_id' => env('BRI_CHANNEL_ID', '00009'),
    'timeout' => (int) env('BRI_TIMEOUT', 9),
    'merchant_id' => env('BRI_QRIS_MERCHANT_ID'),
    'terminal_id' => env('BRI_QRIS_TERMINAL_ID'),
    // SNAP BRIVA Web Service: bills are created and managed at BRI.
    'briva_service_id' => env('BRI_BRIVA_SERVICE_ID'),
    // Credentials agreed with BRI for bank -> merchant requests. These are
    // deliberately separate from our credentials for merchant -> bank calls.
    'callback_client_id' => env('BRI_CALLBACK_CLIENT_ID'),
    'callback_client_secret' => env('BRI_CALLBACK_CLIENT_SECRET'),
    'callback_public_key_path' => env('BRI_CALLBACK_PUBLIC_KEY_PATH'),
    'callback_partner_id' => env('BRI_CALLBACK_PARTNER_ID'),
    'callback_token_ttl' => 900,
    'timestamp_tolerance' => 300,
];
