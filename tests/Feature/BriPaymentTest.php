<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BriPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private Order $order;

    private string $privateKey = '';

    private string $publicKey;

    private string $privatePath;

    private string $publicPath;

    private const ROOT = '/api/webhooks/bri';

    private const TOKEN = self::ROOT.'/snap/v1.0/access-token/b2b';

    private const VA = self::ROOT.'/snap/v1.0/transfer-va/notify-payment-intrabank';

    private const QR = self::ROOT.'/v1.0/qr-dynamic/qr-mpm-notify';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $this->privateKey);
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        $this->privatePath = tempnam(sys_get_temp_dir(), 'bri-private-');
        $this->publicPath = tempnam(sys_get_temp_dir(), 'bri-public-');
        file_put_contents($this->privatePath, $this->privateKey);
        file_put_contents($this->publicPath, $this->publicKey);
        config()->set('bri', [
            'base_url' => 'https://sandbox.partner.api.bri.co.id',
            'client_id' => 'merchant-client', 'client_secret' => 'outbound-secret',
            'private_key_path' => $this->privatePath, 'partner_id' => 'merchant-partner',
            'channel_id' => '00009', 'timeout' => 9,
            'merchant_id' => '00007100010926', 'terminal_id' => '213141251124',
            'briva_service_id' => '77777',
            'callback_client_id' => 'bank-client', 'callback_client_secret' => 'inbound-secret',
            'callback_public_key_path' => $this->publicPath, 'callback_partner_id' => 'bank-partner',
            'callback_token_ttl' => 900, 'timestamp_tolerance' => 300,
        ]);
        config()->set('payments.methods', collect(config('payments.methods'))->map(function (array $method) {
            return in_array($method['code'], ['qris', 'bri_va'], true)
                ? array_merge($method, ['provider' => 'bri', 'enabled' => true]) : $method;
        })->all());
        $this->buyer = User::create([
            'uid' => 'USR0001',
            'name' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'password' => 'secret',
            'role' => 'REGISTERED_USER',
        ]);

        $event = Event::create([
            'event_id' => 'EVT0001',
            'user_id' => $this->buyer->id,
            'title' => 'Konser Senja',
            'slug' => 'konser-senja',
            'pic_name' => 'Panitia',
            'pic_identity_type' => 'ktp',
            'pic_identity_number' => '3200000000000001',
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addWeek()->toDateString(),
            'verification_status' => 'verified',
        ]);

        $ticketType = TicketType::create([
            'event_id' => $event->id,
            'name' => 'Presale',
            'price' => 150000,
            'quota' => 98,
        ]);

        $this->order = Order::create([
            'order_number' => 'ORD202608260001',
            'buyer_id' => $this->buyer->id,
            'event_id' => $event->id,
            'status' => OrderStatus::PendingPayment,
            'total_price' => 300000,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->order->items()->create([
            'ticket_type_id' => $ticketType->id,
            'ticket_type_name' => $ticketType->name,
            'unit_price' => 150000,
            'quantity' => 2,
            'subtotal' => 300000,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->privatePath)) {
            unlink($this->privatePath);
        }
        if (isset($this->publicPath)) {
            unlink($this->publicPath);
        }
        parent::tearDown();
    }

    private function fakeBank(array $overrides = []): void
    {
        Http::fake($overrides + [
            '*/snap/v1.0/access-token/b2b' => Http::response(['accessToken' => 'bank-access-token', 'expiresIn' => '900']),
            '*/snap/v1.0/transfer-va/create-va' => fn ($r) => Http::response([
                'responseCode' => '2002700', 'virtualAccountData' => $r->data(),
            ]),
            '*/snap/v1.0/transfer-va/delete-va' => Http::response(['responseCode' => '2003100']),
            '*/snap/v1.1/qr/qr-mpm-generate' => fn ($r) => Http::response([
                'responseCode' => '2004700', 'partnerReferenceNo' => $r['partnerReferenceNo'],
                'referenceNo' => '409676201434', 'qrContent' => '000201-BRI-QR',
            ]),
        ]);
    }

    private function checkout(string $method = 'bri_va')
    {
        return $this->actingAs($this->buyer, 'api')->postJson('/api/orders/'.$this->order->order_number.'/payments', ['method_code' => $method]);
    }

    private function payment(): Payment
    {
        $id = DB::table('bri_payment_references')->orderByDesc('id')->value('payment_id');

        return $id ? Payment::findOrFail($id) : Payment::latest()->firstOrFail();
    }

    private function token(): string
    {
        $timestamp = now('UTC')->format('Y-m-d\TH:i:s.vP');
        openssl_sign('bank-client|'.$timestamp, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        $response = $this->postJson(self::TOKEN, ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => 'bank-client', 'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => base64_encode($signature),
        ])->assertOk()->assertJsonPath('responseCode', '2007300');

        return $response->json('accessToken');
    }

    private function vaPayload(): array
    {
        $p = $this->payment();

        return [
            'partnerServiceId' => '   77777', 'customerNo' => $p->provider_method_reference,
            'virtualAccountNo' => '   '.$p->account_number,
            'paymentRequestId' => '2027912345671234567',
            'trxDateTime' => now()->toIso8601String(),
            'additionalInfo' => ['paymentAmount' => '300000', 'passApp' => 'must-not-be-logged'],
        ];
    }

    private function qrPayload(): array
    {
        return [
            'originalReferenceNo' => $this->payment()->provider_reference,
            'originalPartnerReferenceNo' => $this->payment()->provider_method_reference,
            'latestTransactionStatus' => '00',
            'amount' => ['value' => '300000.00', 'currency' => 'IDR'],
        ];
    }

    private function sendCallback(string $path, array $body, ?string $token = null, array $overrides = [])
    {
        $token ??= $this->token();
        $timestamp = now('UTC')->format('Y-m-d\TH:i:s.vP');
        // Construct independently of the production helper.
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $payload = 'POST:'.$path.':'.$token.':'.hash('sha256', $json).':'.$timestamp;
        $signature = base64_encode(hash_hmac('sha512', $payload, 'inbound-secret', true));

        return $this->postJson($path, $body, array_merge([
            'Authorization' => 'Bearer '.$token, 'X-PARTNER-ID' => 'bank-partner',
            'CHANNEL-ID' => '00003', 'X-EXTERNAL-ID' => '123456789012',
            'X-TIMESTAMP' => $timestamp, 'X-SIGNATURE' => $signature,
        ], $overrides));
    }

    public function test_briva_is_created_at_bri_with_the_order_deadline_and_signed_body(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated()->assertJsonPath('data.provider', 'bri');
        $p = $this->payment();
        $this->assertSame('777770000000001', $p->account_number);
        Http::assertSent(function ($r) use ($p) {
            if (! str_ends_with($r->url(), '/transfer-va/create-va')) {
                return false;
            }
            $this->assertSame('   77777', $r['partnerServiceId']);
            $this->assertSame('   '.$p->account_number, $r['virtualAccountNo']);
            $this->assertSame('300000.00', $r['totalAmount']['value']);
            $this->assertSame($p->expires_at->timestamp, Carbon::parse($r['expiredDate'])->timestamp);
            $this->assertMatchesRegularExpression('/^\d{9}$/', $r->header('X-EXTERNAL-ID')[0]);
            $payload = 'POST:/snap/v1.0/transfer-va/create-va:bank-access-token:'.hash('sha256', $r->body()).':'.$r->header('X-TIMESTAMP')[0];
            $this->assertSame(base64_encode(hash_hmac('sha512', $payload, 'outbound-secret', true)), $r->header('X-SIGNATURE')[0]);

            return true;
        });
        $this->checkout()->assertCreated()->assertJsonPath('data.reference_id', $p->reference_id);
        Http::assertSentCount(2);
    }

    public function test_token_request_uses_rsa_and_tokens_are_reused_for_both_products(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $this->checkout('qris')->assertCreated();
        Http::assertSent(function ($r) {
            if (! str_ends_with($r->url(), '/access-token/b2b')) {
                return false;
            }
            $this->assertSame(1, openssl_verify('merchant-client|'.$r->header('X-TIMESTAMP')[0], base64_decode($r->header('X-SIGNATURE')[0]), $this->publicKey, OPENSSL_ALGO_SHA256));

            return true;
        });
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/access-token/b2b')));
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/delete-va'));
        $this->assertSame('000201-BRI-QR', $this->payment()->qr_string);
    }

    public function test_briva_notification_preserves_padding_settles_and_is_idempotent(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $payload = $this->vaPayload();
        $this->sendCallback(self::VA, $payload)->assertOk()->assertJsonPath('responseCode', '2003400');
        $this->sendCallback(self::VA, $payload)->assertOk();
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertSame(2, Ticket::where('order_id', $this->order->id)->count());
        $this->assertSame(PaymentStatus::Paid, $this->payment()->status);
        $this->assertStringNotContainsString('must-not-be-logged', DB::table('webhook_deliveries')->value('payload'));
    }

    public function test_qris_callback_settles_and_duplicate_does_not_flag_a_refund(): void
    {
        $this->fakeBank();
        $this->checkout('qris')->assertCreated();
        $payload = $this->qrPayload();
        $this->sendCallback(self::QR, $payload)->assertOk()->assertJsonPath('responseCode', '2005200');
        $this->sendCallback(self::QR, $payload)->assertOk();
        $this->assertSame(2, Ticket::where('order_id', $this->order->id)->count());
        $this->assertFalse($this->payment()->requires_refund);
    }

    public function test_wrong_signature_partner_expired_token_and_stale_timestamp_are_rejected(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $body = $this->vaPayload();
        $token = $this->token();
        foreach ([['X-SIGNATURE' => 'bad'], ['X-PARTNER-ID' => 'someone-else'], ['X-TIMESTAMP' => now()->subMinutes(6)->toIso8601String()]] as $bad) {
            $this->sendCallback(self::VA, $body, $token, $bad)->assertUnauthorized();
        }
        $this->travel(16)->minutes();
        $this->sendCallback(self::VA, $body, $token)->assertUnauthorized();
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_forged_callback_token_request_and_missing_configuration_fail_closed(): void
    {
        $this->postJson(self::TOKEN, ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => 'bank-client', 'X-TIMESTAMP' => now()->toIso8601String(), 'X-SIGNATURE' => base64_encode('forged'),
        ])->assertUnauthorized();
        config()->set('bri.callback_client_secret', null);
        $this->checkout()->assertStatus(502);
        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::Failed, $this->payment()->status);
    }

    public function test_briva_amount_mismatch_is_audited_without_issuing_tickets(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $body = $this->vaPayload();
        $body['additionalInfo']['paymentAmount'] = '299999';
        $this->sendCallback(self::VA, $body)->assertNotFound();
        $this->assertDatabaseHas('webhook_deliveries', ['provider' => 'bri', 'status' => 'unmatched']);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertSame(PaymentStatus::Pending, $this->payment()->status);
    }

    public function test_qris_missing_amount_wrong_currency_and_nonpaid_status_do_not_issue_tickets(): void
    {
        $this->fakeBank();
        $this->checkout('qris')->assertCreated();
        $body = $this->qrPayload();
        unset($body['amount']);
        $this->sendCallback(self::QR, $body)->assertBadRequest();
        $body = $this->qrPayload();
        $body['amount']['currency'] = 'USD';
        $this->sendCallback(self::QR, $body)->assertBadRequest();
        $body = $this->qrPayload();
        $body['latestTransactionStatus'] = '03';
        $this->sendCallback(self::QR, $body)->assertOk();
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_late_qris_payment_after_order_expiry_is_flagged_for_refund(): void
    {
        $this->fakeBank();
        $this->checkout('qris')->assertCreated();
        $this->order->update(['status' => OrderStatus::Expired]);
        $this->sendCallback(self::QR, $this->qrPayload())->assertOk();
        $this->assertTrue($this->payment()->requires_refund);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_qris_inquiry_can_reconcile_a_missing_notification(): void
    {
        $this->fakeBank();
        $this->checkout('qris')->assertCreated();
        Http::fake(['*/snap/v1.1/qr/qr-mpm-query' => Http::response([
            'responseCode' => '2005100', ...$this->qrPayload(), 'paidTime' => now()->toIso8601String(),
        ])]);
        $this->artisan('payments:bri-inquire', ['reference' => $this->payment()->reference_id])->assertSuccessful();
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertDatabaseCount('tickets', 2);
    }

    public function test_uncertain_create_response_prevents_another_charge(): void
    {
        $this->fakeBank(['*/snap/v1.0/transfer-va/create-va' => Http::response(['responseCode' => '5042700'], 504)]);
        $this->checkout()->assertStatus(502);
        $this->assertSame(PaymentStatus::Pending, $this->payment()->status);
        $this->checkout()->assertStatus(502);
        $this->checkout('qris')->assertStatus(502);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_uncertain_briva_can_be_settled_by_a_verified_notification(): void
    {
        $this->fakeBank(['*/snap/v1.0/transfer-va/create-va' => Http::response(['responseCode' => '5042700'], 504)]);
        $this->checkout()->assertStatus(502);
        $payload = $this->vaPayload();
        $payload['virtualAccountNo'] = '   '.$this->payment()->provider_reference;
        $this->sendCallback(self::VA, $payload)->assertOk();
        $this->assertSame(PaymentStatus::Paid, $this->payment()->status);
        $this->assertDatabaseCount('tickets', 2);
    }

    public function test_unknown_va_and_wrong_customer_are_not_settled(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $payload = $this->vaPayload();
        $payload['customerNo'] = '9999999999';
        $this->sendCallback(self::VA, $payload)->assertNotFound();
        $payload['virtualAccountNo'] = '   777779999999999';
        $this->sendCallback(self::VA, $payload)->assertNotFound();
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_qris_partner_reference_and_overpayment_must_match(): void
    {
        $this->fakeBank();
        $this->checkout('qris')->assertCreated();
        $payload = $this->qrPayload();
        $payload['originalPartnerReferenceNo'] = '9999999999999';
        $this->sendCallback(self::QR, $payload)->assertNotFound();
        $payload = $this->qrPayload();
        $payload['amount']['value'] = '300001.00';
        $this->sendCallback(self::QR, $payload)->assertNotFound();
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_briva_paid_flag_without_actual_amount_requires_reconciliation(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        Http::fake(['*/snap/v1.0/transfer-va/status' => Http::response([
            'responseCode' => '2002600',
            'virtualAccountData' => [
                'virtualAccountNo' => '   '.$this->payment()->account_number,
                'customerNo' => $this->payment()->provider_method_reference,
            ],
            'additionalInfo' => ['paidStatus' => 'Y'],
        ])]);
        $this->artisan('payments:bri-inquire', ['reference' => $this->payment()->reference_id])->assertFailed();
        $this->assertDatabaseCount('tickets', 0);
        $this->assertSame(PaymentStatus::Pending, $this->payment()->status);
    }

    public function test_ticket_failure_rolls_back_settlement_and_is_audited(): void
    {
        $this->fakeBank();
        $this->checkout()->assertCreated();
        $this->mock(OrderService::class, function ($mock) {
            $mock->shouldReceive('markPaid')->once()->andThrow(new \RuntimeException('Temporary failure'));
        });
        $this->sendCallback(self::VA, $this->vaPayload())->assertStatus(500);
        $this->assertSame(PaymentStatus::Pending, $this->payment()->status);
        $this->assertNull(DB::table('bri_payment_references')->value('bank_transaction_id'));
        $this->assertDatabaseHas('webhook_deliveries', ['provider' => 'bri', 'status' => 'failed']);
        $this->assertDatabaseCount('tickets', 0);
    }
}
