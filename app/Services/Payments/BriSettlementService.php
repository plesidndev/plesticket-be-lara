<?php

namespace App\Services\Payments;

use App\Enums\PaymentProvider;
use App\Enums\WebhookDeliveryStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\Data\WebhookEvent;
use App\Services\PaymentService;
use Illuminate\Support\Facades\DB;

class BriSettlementService
{
    public function __construct(private readonly PaymentService $payments) {}

    public function apply(WebhookEvent $event): WebhookDeliveryStatus
    {
        return DB::transaction(function () use ($event) {
            $payment = Payment::where('provider', PaymentProvider::Bri->value)->where('reference_id', $event->referenceId)->first();
            if (! $payment) {
                return WebhookDeliveryStatus::Unmatched;
            }
            // Serialize callbacks for different methods on the same order too.
            Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($event->amount === null || number_format($event->amount, 2, '.', '') !== $payment->amount) {
                throw new PaymentGatewayException('BRI amount does not match the payment.');
            }
            $bankId = isset($event->raw['virtualAccountNo'])
                ? 'va:'.($event->raw['paymentRequestId'] ?? '')
                : 'qr:'.$event->providerReference;
            $reference = DB::table('bri_payment_references')->where('payment_id', $payment->id)->first();
            if (! $reference) {
                throw new PaymentGatewayException('BRI payment reference is missing.');
            }
            if ($reference->bank_transaction_id !== null && $reference->bank_transaction_id !== $bankId) {
                throw new PaymentGatewayException('A different BRI transaction already settled this payment; review for refund.');
            }
            // A unique bank transaction cannot settle two merchant payments.
            DB::table('bri_payment_references')->where('id', $reference->id)->update(['bank_transaction_id' => $bankId]);

            return $this->payments->applyWebhook($event);
        }, 3);
    }
}
