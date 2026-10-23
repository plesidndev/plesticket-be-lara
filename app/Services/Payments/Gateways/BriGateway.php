<?php

namespace App\Services\Payments\Gateways;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Payment;
use App\Services\Payments\BriSnapClient;
use App\Services\Payments\Contracts\PaymentGatewayInterface;
use App\Services\Payments\Data\ChargeResult;
use App\Services\Payments\Data\PaymentMethod;
use App\Services\Payments\Data\WebhookEvent;
use App\Services\Payments\PaymentGatewayException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BriGateway implements PaymentGatewayInterface
{
    public function __construct(private readonly BriSnapClient $client) {}

    public function createCharge(Payment $payment, PaymentMethod $method): ChargeResult
    {
        // Fail before publishing an instruction if inbound authentication has
        // not been provisioned. Both products depend on authenticated callbacks.
        foreach (['callback_client_id', 'callback_client_secret', 'callback_public_key_path', 'callback_partner_id'] as $key) {
            $this->client->required($key);
        }
        $callbackKey = $this->client->required('callback_public_key_path');
        if (! is_readable($callbackKey) || ! @openssl_pkey_get_public(file_get_contents($callbackKey))) {
            throw new PaymentGatewayException('BRI callback public key is invalid or unreadable.');
        }
        if ($method->type === PaymentType::VirtualAccount) {
            $service = trim($this->client->required('briva_service_id'));
            if (! preg_match('/^\d{5}$/D', $service)) {
                throw new PaymentGatewayException('BRI BRIVA service ID must contain five digits.');
            }
            $sequence = $this->reference($payment);
            if ($sequence > 9999999999) {
                throw new PaymentGatewayException('BRI customer number sequence is exhausted.');
            }
            $customer = str_pad((string) $sequence, 10, '0', STR_PAD_LEFT);
            $fields = [
                'partnerServiceId' => str_pad($service, 8, ' ', STR_PAD_LEFT),
                'customerNo' => $customer,
                'virtualAccountNo' => str_pad($service, 8, ' ', STR_PAD_LEFT).$customer,
                'virtualAccountName' => mb_substr($payment->order?->buyer?->name ?? 'Plesticket', 0, 40),
                'totalAmount' => ['value' => $payment->amount, 'currency' => 'IDR'],
                'expiredDate' => $payment->expires_at->toIso8601String(),
                'trxId' => $payment->reference_id,
                'additionalInfo' => ['description' => 'Plesticket ticket payment'],
            ];
            // Persist the attempted identifiers before the network call so an
            // ambiguous timeout can be reconciled without allocating a new VA.
            $payment->update([
                'provider_reference' => $service.$customer,
                'provider_method_reference' => $customer,
                'provider_payload' => ['request' => $fields, 'uncertain' => true],
            ]);
            $result = $this->client->post('/snap/v1.0/transfer-va/create-va', $fields);
            $data = $result['virtualAccountData'] ?? [];
            if (($data['customerNo'] ?? null) !== $customer
                || trim($data['virtualAccountNo'] ?? '') !== $service.$customer
                || ($data['trxId'] ?? null) !== $payment->reference_id
                || ($data['totalAmount']['value'] ?? null) !== $payment->amount
                || ($data['totalAmount']['currency'] ?? null) !== 'IDR') {
                throw new PaymentGatewayException('BRI returned mismatched VA instructions.', ['uncertain' => true]);
            }
            try {
                $bankExpiry = isset($data['expiredDate']) ? Carbon::parse($data['expiredDate']) : null;
            } catch (\Throwable) {
                $bankExpiry = null;
            }
            if (! $bankExpiry || $bankExpiry->isPast() || $bankExpiry->greaterThan($payment->expires_at)) {
                throw new PaymentGatewayException('BRI returned an invalid VA expiry.', ['uncertain' => true]);
            }

            return new ChargeResult(
                providerReference: $service.$customer,
                providerMethodReference: $customer,
                accountNumber: $service.$customer,
                expiresAt: $bankExpiry,
                raw: $result,
            );
        }
        if ($method->type !== PaymentType::Qris) {
            throw new PaymentGatewayException('Unsupported BRI payment type.');
        }
        $merchant = $this->client->required('merchant_id');
        $terminal = $this->client->required('terminal_id');
        $partnerReference = str_pad((string) $this->reference($payment), 13, '0', STR_PAD_LEFT);
        $payment->update(['provider_method_reference' => $partnerReference, 'provider_payload' => ['uncertain' => true]]);
        $result = $this->client->post('/snap/v1.1/qr/qr-mpm-generate', [
            'partnerReferenceNo' => $partnerReference,
            'amount' => ['value' => $payment->amount, 'currency' => 'IDR'],
            'merchantId' => $merchant,
            'terminalId' => $terminal,
        ]);
        if (! is_string($result['qrContent'] ?? null) || $result['qrContent'] === ''
            || ! is_string($result['referenceNo'] ?? null) || $result['referenceNo'] === ''
            || ($result['partnerReferenceNo'] ?? null) !== $partnerReference) {
            throw new PaymentGatewayException('BRI returned incomplete QR instructions.', ['uncertain' => true]);
        }

        return new ChargeResult(
            providerReference: $result['referenceNo'],
            providerMethodReference: $partnerReference,
            qrString: $result['qrContent'],
            expiresAt: $payment->expires_at,
            raw: $result,
        );
    }

    private function reference(Payment $payment): int
    {
        $existing = DB::table('bri_payment_references')->where('payment_id', $payment->id)->value('id');

        return $existing ?? DB::table('bri_payment_references')->insertGetId(['payment_id' => $payment->id, 'created_at' => now()]);
    }

    public function voidCharge(Payment $payment): void
    {
        if ($payment->type === PaymentType::VirtualAccount && $payment->provider_method_reference) {
            $this->client->request('DELETE', '/snap/v1.0/transfer-va/delete-va', $this->vaFields($payment));
        }
        // The QRIS v1.1 product has no documented cancel endpoint. A late paid
        // QR is settled/refunded by PaymentService even after switching methods.
    }

    public function verifyWebhook(Request $request): bool
    {
        return $this->client->verifyCallback($request);
    }

    public function parseWebhook(array $payload): ?WebhookEvent
    {
        // Used by the admin audit replay as well as the live endpoint. Always
        // resolve BRI-owned references; never trust a merchant reference alone.
        if (isset($payload['virtualAccountNo'])) {
            $payment = Payment::where('provider', PaymentProvider::Bri->value)
                ->where('type', PaymentType::VirtualAccount->value)
                ->where('provider_reference', trim((string) $payload['virtualAccountNo']))->first();
            $value = $payload['additionalInfo']['paymentAmount'] ?? null;
            if (! is_string($value) || ! preg_match('/^\d{1,12}(?:\.\d{2})?$/D', $value)) {
                return null;
            }
            $amount = ['value' => number_format((float) $value, 2, '.', ''), 'currency' => 'IDR'];
            $bankReference = $payment?->provider_reference;
            $paidAt = $payload['trxDateTime'] ?? null;
            if (! $payment || trim((string) ($payload['partnerServiceId'] ?? '')) !== trim((string) config('bri.briva_service_id'))
                || ($payload['customerNo'] ?? null) !== $payment->provider_method_reference
                || ! is_string($payload['paymentRequestId'] ?? null) || $payload['paymentRequestId'] === '' || ! $paidAt) {
                return null;
            }
        } else {
            if (($payload['latestTransactionStatus'] ?? null) !== '00') {
                return null;
            }
            $payment = Payment::where('provider', PaymentProvider::Bri->value)
                ->where('type', PaymentType::Qris->value)
                ->where(function ($query) use ($payload) {
                    $query->where('provider_reference', $payload['originalReferenceNo'] ?? '');
                    if (is_string($payload['originalPartnerReferenceNo'] ?? null) && strlen($payload['originalPartnerReferenceNo']) === 13) {
                        $query->orWhere(function ($query) use ($payload) {
                            $query->whereNull('provider_reference')->where('provider_method_reference', $payload['originalPartnerReferenceNo']);
                        });
                    }
                })->first();
            $amount = $payload['amount'] ?? null;
            $bankReference = $payload['originalReferenceNo'] ?? null;
            $paidAt = $payload['paidTime'] ?? null;
            if (isset($payload['originalPartnerReferenceNo']) && $payment) {
                $partnerReference = $payload['originalPartnerReferenceNo'];
                if ($partnerReference !== $payment->provider_method_reference
                    && ! (is_string($partnerReference) && strlen($partnerReference) === 6 && $partnerReference === substr($payment->provider_method_reference, -6))) {
                    return null;
                }
            }
        }
        if (! $payment || ! is_array($amount) || ($amount['currency'] ?? null) !== 'IDR'
            || ! is_string($amount['value'] ?? null) || ! preg_match('/^\d{1,12}\.\d{2}$/D', $amount['value'])
            || $amount['value'] !== $payment->amount || ! is_string($bankReference) || $bankReference === '') {
            return null;
        }
        try {
            $paidAt = $paidAt ? Carbon::parse($paidAt) : now();
        } catch (\Throwable) {
            return null;
        }

        return new WebhookEvent(
            referenceId: $payment->reference_id,
            status: PaymentStatus::Paid,
            providerReference: $bankReference,
            amount: (float) $amount['value'],
            paidAt: $paidAt,
            raw: $payload,
        );
    }

    public function vaFields(Payment $payment): array
    {
        $serviceId = str_pad(trim($this->client->required('briva_service_id')), 8, ' ', STR_PAD_LEFT);

        return [
            'partnerServiceId' => $serviceId,
            'customerNo' => $payment->provider_method_reference,
            'virtualAccountNo' => $serviceId.$payment->provider_method_reference,
            'trxId' => $payment->reference_id,
        ];
    }

    public function inquireBriva(Payment $payment): ?WebhookEvent
    {
        $fields = $this->vaFields($payment);
        unset($fields['trxId']);
        $fields['inquiryRequestId'] = (string) Str::uuid();
        $result = $this->client->post('/snap/v1.0/transfer-va/status', $fields);
        $data = $result['virtualAccountData'] ?? [];
        if (trim($data['virtualAccountNo'] ?? '') !== $payment->provider_reference
            || ($data['customerNo'] ?? null) !== $payment->provider_method_reference) {
            throw new PaymentGatewayException('BRI status reference does not match the payment.');
        }
        if (($result['additionalInfo']['paidStatus'] ?? null) !== 'Y') {
            return null;
        }
        // Status does not contain the actual paid amount. Do not issue tickets
        // from a paid flag alone; obtain the amount through push notification
        // or the bank report/reconciliation process.
        throw new PaymentGatewayException('BRIVA is paid at BRI; reconcile the paid amount through notification or the bank report.');
    }

    public function inquireQris(Payment $payment): ?WebhookEvent
    {
        if (! $payment->provider_reference) {
            throw new PaymentGatewayException('BRI reference is missing; manual reconciliation is required.');
        }
        $result = $this->client->post('/snap/v1.1/qr/qr-mpm-query', [
            'originalReferenceNo' => $payment->provider_reference,
            'serviceCode' => '47',
            'additionalInfo' => ['terminalId' => $this->client->required('terminal_id')],
        ]);
        if (($result['originalReferenceNo'] ?? null) !== $payment->provider_reference) {
            throw new PaymentGatewayException('BRI inquiry reference does not match the payment.');
        }

        return $this->parseWebhook($result);
    }
}
