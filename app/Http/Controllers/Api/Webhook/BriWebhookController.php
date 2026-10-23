<?php

namespace App\Http\Controllers\Api\Webhook;

use App\Enums\PaymentProvider;
use App\Enums\WebhookDeliveryStatus;
use App\Http\Controllers\Controller;
use App\Repositories\Contracts\WebhookDeliveryRepositoryInterface;
use App\Services\Payments\BriSettlementService;
use App\Services\Payments\BriSnapClient;
use App\Services\Payments\Gateways\BriGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class BriWebhookController extends Controller
{
    public function token(Request $request, BriSnapClient $client): JsonResponse
    {
        if ($request->input('grantType') !== 'client_credentials') {
            return $this->reply('4007300', 'Invalid grantType');
        }
        $token = $client->issueCallbackToken($request);
        if (! $token) {
            return $this->reply('4017300', 'Unauthorized');
        }

        return response()->json([
            'responseCode' => '2007300', 'responseMessage' => 'Successful',
            'accessToken' => $token, 'tokenType' => 'BearerToken',
            'expiresIn' => (string) config('bri.callback_token_ttl', 900),
        ]);
    }

    public function briva(Request $request, BriGateway $gateway, BriSettlementService $settlement, WebhookDeliveryRepositoryInterface $deliveries): JsonResponse
    {
        return $this->notify($request, $gateway, $settlement, $deliveries, false);
    }

    public function qris(Request $request, BriGateway $gateway, BriSettlementService $settlement, WebhookDeliveryRepositoryInterface $deliveries): JsonResponse
    {
        return $this->notify($request, $gateway, $settlement, $deliveries, true);
    }

    private function notify(Request $request, BriGateway $gateway, BriSettlementService $settlement, WebhookDeliveryRepositoryInterface $deliveries, bool $qris): JsonResponse
    {
        $service = $qris ? '52' : '34';
        if (! $gateway->verifyWebhook($request)) {
            return $this->reply('401'.$service.'00', 'Unauthorized');
        }
        $payload = json_decode($request->getContent(), true);
        $rules = $qris ? [
            'originalReferenceNo' => 'required|string|max:100',
            'originalPartnerReferenceNo' => 'required|string|max:64',
            'latestTransactionStatus' => 'required|string|size:2',
            'amount.value' => ['required', 'string', 'regex:/^\d{1,12}\.\d{2}$/D'],
            'amount.currency' => 'required|in:IDR',
        ] : [
            'partnerServiceId' => 'required|string|max:8',
            'customerNo' => ['required', 'string', 'regex:/^\d{1,13}$/D'],
            'virtualAccountNo' => 'required|string|max:28',
            'paymentRequestId' => ['required', 'string', 'regex:/^\d{1,30}$/D'],
            'trxDateTime' => 'required|date',
            'additionalInfo.paymentAmount' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{2})?$/D'],
        ];
        if (Validator::make($payload, $rules)->fails()) {
            return $this->reply('400'.$service.'02', 'Invalid Mandatory Field');
        }
        // Do not store optional legacy credentials in the audit trail.
        unset($payload['additionalInfo']['passApp'], $payload['passApp']);
        $event = $gateway->parseWebhook($payload);
        $delivery = $deliveries->record([
            'provider' => PaymentProvider::Bri,
            'event_type' => $qris ? 'qris.notification' : 'briva.notification',
            'reference_id' => $event?->referenceId,
            'status' => WebhookDeliveryStatus::Received,
            'payload' => $payload,
        ]);
        if ($qris && $payload['latestTransactionStatus'] !== '00') {
            $deliveries->settle($delivery, WebhookDeliveryStatus::Ignored);

            return $this->reply('2005200', 'Successful');
        }
        if (! $event) {
            $deliveries->settle($delivery, WebhookDeliveryStatus::Unmatched, 'Reference or amount does not match a BRI payment.');

            return $this->reply('404'.$service.'16', 'Reference or amount does not match');
        }
        try {
            $outcome = $settlement->apply($event);
            $deliveries->settle($delivery, $outcome);
        } catch (\Throwable $e) {
            $deliveries->settle($delivery, WebhookDeliveryStatus::Failed, 'BRI settlement failed; review transaction.');
            Log::error('BRI settlement failed.', ['delivery_id' => $delivery->id, 'exception' => get_class($e)]);

            return $this->reply('500'.$service.'00', 'Processing failed');
        }
        $extra = $qris ? [] : ['virtualAccountData' => [
            'partnerServiceId' => $payload['partnerServiceId'],
            'customerNo' => $payload['customerNo'],
            'virtualAccountNo' => $payload['virtualAccountNo'],
            'paymentRequestId' => $payload['paymentRequestId'],
            'trxDateTime' => $payload['trxDateTime'],
            'paymentStatus' => 'Success',
        ]];

        return $this->reply('200'.$service.'00', 'Successful', $extra);
    }

    private function reply(string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['responseCode' => $code, 'responseMessage' => $message, ...$extra], (int) substr($code, 0, 3));
    }
}
