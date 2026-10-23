<?php

namespace App\Enums;

/**
 * The gateway that actually processes a payment.
 *
 * Each provider has a matching implementation of PaymentGatewayInterface,
 * wired in config/payments.php under `providers`.
 */
enum PaymentProvider: string
{
    case Xendit = 'xendit';
    case Bri = 'bri';
    case Manual = 'manual';

    public function label(): string
    {
        return match($this) {
            self::Xendit => 'Xendit',
            self::Bri => 'BRIAPI',
            self::Manual => 'Manual Verification',
        };
    }
}
