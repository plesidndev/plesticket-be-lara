<?php

namespace App\Console\Commands;

use App\Enums\PaymentProvider;
use App\Enums\PaymentType;
use App\Enums\WebhookDeliveryStatus;
use App\Models\Payment;
use App\Repositories\Contracts\WebhookDeliveryRepositoryInterface;
use App\Services\Payments\BriSettlementService;
use App\Services\Payments\Gateways\BriGateway;
use App\Services\Payments\PaymentGatewayException;
use Illuminate\Console\Command;

class ReconcileBriPayment extends Command
{
    protected $signature = 'payments:bri-inquire {reference : Merchant payment reference}';

    protected $description = 'Query BRI payment status; settle QRIS only after verifying its paid amount';

    public function handle(BriGateway $gateway, BriSettlementService $settlement, WebhookDeliveryRepositoryInterface $deliveries): int
    {
        $payment = Payment::where('provider', PaymentProvider::Bri->value)->where('reference_id', $this->argument('reference'))->first();
        if (! $payment) {
            $this->error('BRI payment not found.');

            return self::FAILURE;
        }
        try {
            $event = $payment->type === PaymentType::Qris ? $gateway->inquireQris($payment) : $gateway->inquireBriva($payment);
            if (! $event) {
                $this->info('No confirmed payment with a matching amount. Local status unchanged.');

                return self::SUCCESS;
            }
            $delivery = $deliveries->record([
                'provider' => PaymentProvider::Bri, 'event_type' => 'qris.inquiry',
                'reference_id' => $event->referenceId, 'payload' => $event->raw,
                'status' => WebhookDeliveryStatus::Received,
            ]);
            try {
                $outcome = $settlement->apply($event);
                $deliveries->settle($delivery, $outcome);
            } catch (\Throwable $e) {
                $deliveries->settle($delivery, WebhookDeliveryStatus::Failed, 'BRI inquiry settlement failed.');
                throw $e;
            }
            $this->info('BRI payment reconciled: '.$outcome->value);

            return self::SUCCESS;
        } catch (PaymentGatewayException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
