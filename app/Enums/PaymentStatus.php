<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending   = 'pending';
    case Paid      = 'paid';
    case Expired   = 'expired';
    case Failed    = 'failed';

    /** Superseded because the buyer switched to a different payment method. */
    case Cancelled = 'cancelled';

    /** Manual transfer: proof uploaded, waiting for staff to check the bank. */
    case AwaitingVerification = 'awaiting_verification';

    /** Manual transfer: staff could not match the proof to money received. */
    case Rejected  = 'rejected';

    public function label(): string
    {
        return match($this) {
            self::Pending              => 'Waiting for payment',
            self::Paid                 => 'Paid',
            self::Expired              => 'Expired',
            self::Failed               => 'Failed',
            self::Cancelled            => 'Replaced by another payment method',
            self::AwaitingVerification => 'Waiting for transfer verification',
            self::Rejected             => 'Transfer proof rejected',
        };
    }

    public function isFinal(): bool
    {
        return ! in_array($this, [self::Pending, self::AwaitingVerification], true);
    }
}
