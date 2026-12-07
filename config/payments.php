<?php

use App\Services\Payments\Gateways\BriGateway;
use App\Services\Payments\Gateways\ManualTransferGateway;
use App\Services\Payments\Gateways\XenditGateway;

return [

    /*
    |--------------------------------------------------------------------------
    | Provider → Gateway map
    |--------------------------------------------------------------------------
    |
    | Each App\Enums\PaymentProvider case maps to a class implementing
    | PaymentGatewayInterface. Adding a provider = add a class + a line here.
    |
    */

    'providers' => [
        'xendit' => XenditGateway::class,
        'bri' => BriGateway::class,
        'manual' => ManualTransferGateway::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | How long a payment instruction stays valid
    |--------------------------------------------------------------------------
    |
    | Kept at/below the order's own 30-minute hold so a QR can never outlive
    | the quota reservation it belongs to.
    |
    */

    'expiry_minutes' => (int) env('PAYMENT_EXPIRY_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Manual bank transfer
    |--------------------------------------------------------------------------
    |
    | A transfer takes longer than scanning a QR, so choosing it extends the
    | order's quota hold to this window. The buyer must transfer and upload a
    | proof inside it. Once a proof is in, the hold is frozen until staff
    | approve or reject it; a rejection opens a fresh window for a retry.
    |
    */

    'manual_transfer' => [
        'expiry_minutes' => (int) env('PAYMENT_MANUAL_TRANSFER_EXPIRY_MINUTES', 60),
        'proof_disk'     => env('PAYMENT_PROOF_DISK', 'payment_proofs'),
        'proof_max_kb'   => (int) env('PAYMENT_PROOF_MAX_KB', 5120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment method catalog
    |--------------------------------------------------------------------------
    |
    | The list surfaced by GET /api/payment-methods. Flip `enabled` to expose a
    | method — disabled entries stay here as ready-to-activate scaffolding.
    |
    |   code         unique key the client sends back when creating a payment
    |   provider     which gateway handles it (App\Enums\PaymentProvider)
    |   type         how the buyer pays (App\Enums\PaymentType) — drives grouping
    |   channel_code provider-specific channel identifier
    |
    */

    'methods' => [

        // ---- Default checkout methods --------------------------------------
        [
            'code'         => 'qris',
            'name'         => 'QRIS',
            'description'  => 'Scan with GoPay, OVO, DANA, ShopeePay, or any mobile banking app.',
            'provider'     => env('PAYMENT_QRIS_PROVIDER', 'bri'),
            'type'         => 'qris',
            'channel_code' => 'QRIS',
            'logo_url'     => '/images/payments/qris.png',
            'fee_flat'     => 0,
            'fee_percent'  => (float) env('PAYMENT_QRIS_FEE_PERCENT', 0.7),
            'min_amount'   => 1_000,
            'max_amount'   => 10_000_000,
            'enabled'      => (bool) env('PAYMENT_QRIS_ENABLED', true),
        ],

        [
            'code'         => 'bri_va',
            'name'         => 'Bank BRI Virtual Account',
            'description'  => 'Pay via BRI ATM, BRImo, or internet banking.',
            'provider'     => env('PAYMENT_BRI_VA_PROVIDER', 'bri'),
            'type'         => 'virtual_account',
            'channel_code' => 'BRI_VIRTUAL_ACCOUNT',
            'logo_url'     => '/images/payments/bri.png',
            'fee_flat'     => (int) env('PAYMENT_BRI_VA_FEE_FLAT', 4_000),
            'fee_percent'  => 0,
            'min_amount'   => 10_000,
            'max_amount'   => 50_000_000,
            'enabled'      => (bool) env('PAYMENT_BRI_VA_ENABLED', true),
        ],
        // ---- Optional methods ----------------------------------------------
        [
            'code'         => 'mandiri_va',
            'name'         => 'Bank Mandiri Virtual Account',
            'description'  => 'Pay via Mandiri ATM, Livin\', or internet banking.',
            'provider'     => 'xendit',
            'type'         => 'virtual_account',
            'channel_code' => 'MANDIRI_VIRTUAL_ACCOUNT',
            'logo_url'     => '/images/payments/mandiri.png',
            'fee_flat'     => 4_000,
            'fee_percent'  => 0,
            'min_amount'   => 10_000,
            'max_amount'   => 50_000_000,
            'enabled'      => false,
        ],
        [
            'code'         => 'bank_transfer',
            'name'         => 'Transfer Bank',
            'description'  => 'Transfer ke rekening Plesticket, lalu upload bukti transfer. Pembayaran dicek manual oleh tim kami.',
            'provider'     => 'manual',
            'type'         => 'bank_transfer',
            'channel_code' => env('MANUAL_BANK_CODE', 'MANDIRI'),
            'logo_url'     => env('MANUAL_BANK_LOGO_URL', '/images/payments/mandiri.png'),
            'fee_flat'     => 0,
            'fee_percent'  => 0,
            'min_amount'   => 10_000,
            'max_amount'   => 100_000_000,
            'enabled'      => (bool) env('PAYMENT_MANUAL_TRANSFER_ENABLED', true),
            'account'      => [
                'bank_name'      => env('MANUAL_BANK_NAME', 'Bank Mandiri'),
                'account_number' => env('MANUAL_BANK_ACCOUNT_NUMBER'),
                'account_holder' => env('MANUAL_BANK_ACCOUNT_HOLDER'),
            ],
        ],
    ],
];
