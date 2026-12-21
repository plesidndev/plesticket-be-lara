<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TicketType;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ManualTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $admin;

    private TicketType $ticketType;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('payment_proofs');

        config()->set('payments.methods', collect(config('payments.methods'))->map(function (array $method) {
            if ($method['code'] === 'bank_transfer') {
                $method['enabled'] = true;
                $method['account'] = [
                    'bank_name' => 'Bank Mandiri', 'account_number' => '1234567890', 'account_holder' => 'PT Plesticket',
                ];
            }

            return $method;
        })->all());
        config()->set('payments.manual_transfer.expiry_minutes', 60);

        $this->admin = User::create(['uid' => 'SA0001', 'name' => 'Super Admin', 'email' => 'admin@example.com', 'password' => 'secret', 'role' => 'SUPER_ADMIN']);
        $this->buyer = User::create(['uid' => 'U000001', 'name' => 'Budi', 'email' => 'budi@example.com', 'password' => 'secret', 'role' => 'REGISTERED_USER']);

        $event = Event::create([
            'event_id' => 'EVT0001', 'user_id' => $this->buyer->id, 'title' => 'Konser Senja', 'slug' => 'konser-senja',
            'pic_name' => 'Panitia', 'pic_identity_type' => 'ktp', 'pic_identity_number' => '3200000000000001',
            'start_date' => now()->addWeek()->toDateString(), 'end_date' => now()->addWeek()->toDateString(),
            'verification_status' => 'verified',
        ]);
        $this->ticketType = TicketType::create(['event_id' => $event->id, 'name' => 'Presale', 'price' => 150000, 'quota' => 98]);

        $this->order = Order::create([
            'order_number' => 'PLES2611181200000001', 'buyer_id' => $this->buyer->id, 'event_id' => $event->id,
            'status' => OrderStatus::PendingPayment, 'total_price' => 300000, 'expires_at' => now()->addMinutes(30),
        ]);
        $this->order->items()->create([
            'ticket_type_id' => $this->ticketType->id, 'ticket_type_name' => 'Presale',
            'unit_price' => 150000, 'quantity' => 2, 'subtotal' => 300000,
        ]);
    }

    private function startTransfer(): Payment
    {
        $this->actingAs($this->buyer, 'api')
            ->postJson("/api/orders/{$this->order->order_number}/payments", ['method_code' => 'bank_transfer'])
            ->assertCreated();

        return Payment::firstOrFail();
    }

    private function uploadProof(): TestResponse
    {
        return $this->actingAs($this->buyer, 'api')->post(
            "/api/orders/{$this->order->order_number}/payments/proof",
            ['proof' => UploadedFile::fake()->image('bukti.jpg'), 'sender_name' => 'BUDI SANTOSO', 'sender_bank' => 'BCA'],
            ['Accept' => 'application/json'],
        );
    }

    public function test_choosing_transfer_shows_the_account_and_extends_the_hold(): void
    {
        $response = $this->actingAs($this->buyer, 'api')
            ->postJson("/api/orders/{$this->order->order_number}/payments", ['method_code' => 'bank_transfer'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.instruction.account_number', '1234567890')
            ->assertJsonPath('data.instruction.bank_name', 'Bank Mandiri')
            ->assertJsonPath('data.instruction.account_holder', 'PT Plesticket')
            ->assertJsonPath('data.transfer.proof_uploaded', false);

        $this->assertTrue($this->order->fresh()->expires_at->gt(now()->addMinutes(55)));
        $this->assertNotNull($response->json('data.expires_at'));
    }

    public function test_uploading_a_proof_queues_it_and_freezes_the_hold(): void
    {
        $payment = $this->startTransfer();

        $this->uploadProof()->assertOk()
            ->assertJsonPath('data.status', 'awaiting_verification')
            ->assertJsonPath('data.transfer.proof_uploaded', true)
            ->assertJsonPath('data.transfer.sender_bank', 'BCA');

        $payment->refresh();
        Storage::disk('payment_proofs')->assertExists($payment->proof_path);
        $this->assertNull($this->order->fresh()->expires_at);

        // The sweeper must leave an order under review alone.
        $this->travel(3)->hours();
        $this->artisan('orders:expire')->assertSuccessful();
        $this->assertSame(OrderStatus::PendingPayment, $this->order->fresh()->status);
    }

    public function test_a_proof_is_required_and_must_be_an_image_or_pdf(): void
    {
        $this->startTransfer();

        $this->actingAs($this->buyer, 'api')
            ->post("/api/orders/{$this->order->order_number}/payments/proof", [], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('proof');

        $this->actingAs($this->buyer, 'api')->post(
            "/api/orders/{$this->order->order_number}/payments/proof",
            ['proof' => UploadedFile::fake()->create('bukti.exe', 10, 'application/octet-stream')],
            ['Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonValidationErrors('proof');
    }

    public function test_uploading_without_choosing_transfer_is_refused(): void
    {
        $this->uploadProof()->assertStatus(422);
    }

    public function test_buyer_cannot_switch_method_or_cancel_while_under_review(): void
    {
        $this->startTransfer();
        $this->uploadProof()->assertOk();

        $this->actingAs($this->buyer, 'api')
            ->postJson("/api/orders/{$this->order->order_number}/payments", ['method_code' => 'qris'])
            ->assertStatus(422);

        $this->actingAs($this->buyer, 'api')
            ->postJson("/api/orders/{$this->order->order_number}/cancel")
            ->assertStatus(422);
    }

    public function test_admin_approval_settles_the_order_and_issues_tickets(): void
    {
        $payment = $this->startTransfer();
        $this->uploadProof()->assertOk();

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/transfers')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order.order_number', $this->order->order_number)
            ->assertJsonPath('data.0.sender_name', 'BUDI SANTOSO')
            ->assertJsonPath('data.0.proof_type', 'image');

        $this->actingAs($this->admin, 'api')->get("/api/admin/transfers/{$payment->id}/proof")->assertOk();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/transfers/{$payment->id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.verified_by.uid', 'SA0001')
            ->assertJsonPath('data.requires_refund', false);

        $order = $this->order->fresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('bank_transfer', $order->payment_method);
        $this->assertSame(2, $order->tickets()->count());

        // A second click does not issue a second set.
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/transfers/{$payment->id}/approve")->assertStatus(422);
        $this->assertSame(2, $order->tickets()->count());
    }

    public function test_rejection_lets_the_buyer_transfer_again(): void
    {
        $payment = $this->startTransfer();
        $this->uploadProof()->assertOk();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/transfers/{$payment->id}/reject", [])->assertStatus(422);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/transfers/{$payment->id}/reject", ['reason' => 'Dana belum masuk ke rekening.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame(PaymentStatus::Rejected, $payment->fresh()->status);
        $order = $this->order->fresh();
        $this->assertSame(OrderStatus::PendingPayment, $order->status);
        $this->assertTrue($order->expires_at->gt(now()->addMinutes(55)));

        // The buyer sees why, then starts over with a new instruction.
        $this->actingAs($this->buyer, 'api')->getJson("/api/orders/{$this->order->order_number}/payments")
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.transfer.rejection_reason', 'Dana belum masuk ke rekening.');

        $this->startTransfer();
        $this->uploadProof()->assertOk()->assertJsonPath('data.status', 'awaiting_verification');
        $this->assertSame(2, Payment::count());
    }

    public function test_approving_a_transfer_on_a_cancelled_order_goes_to_the_refund_queue(): void
    {
        $payment = $this->startTransfer();
        $this->uploadProof()->assertOk();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/orders/{$this->order->order_number}/cancel")->assertOk();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/transfers/{$payment->id}/approve")->assertOk()
            ->assertJsonPath('data.requires_refund', true);

        $this->assertSame(0, $this->order->fresh()->tickets()->count());
    }

    public function test_the_queue_requires_the_transfers_permission(): void
    {
        $admin = User::create(['uid' => 'AD0001', 'name' => 'Admin', 'email' => 'ad@example.com', 'password' => 'secret', 'role' => 'ADMIN']);
        $admin->permissions()->create(['permission' => 'console.access']);

        $this->actingAs($admin, 'api')->getJson('/api/admin/transfers')->assertForbidden();
        $this->actingAs($this->buyer, 'api')->getJson('/api/admin/transfers')->assertForbidden();
    }

    public function test_bank_transfer_is_only_offered_when_there_is_an_account_to_pay_into(): void
    {
        $codes = fn () => collect($this->getJson('/api/payment-methods')->assertOk()->json('data'))->flatMap(fn (array $group) => $group['methods'])->pluck('code')->all();
        $this->assertContains('bank_transfer', $codes());

        config()->set('payments.methods', collect(config('payments.methods'))->map(function (array $method) {
            if ($method['code'] === 'bank_transfer') {
                $method['account']['account_number'] = null;
            }

            return $method;
        })->all());

        $this->assertNotContains('bank_transfer', $codes());
    }

    public function test_each_method_says_how_long_the_seats_are_held(): void
    {
        $methods = collect($this->getJson('/api/payment-methods')->assertOk()->json('data'))->flatMap(fn (array $group) => $group['methods'])->keyBy('code');

        $this->assertSame(60, $methods['bank_transfer']['hold_minutes']);
    }

    public function test_the_status_column_fits_every_payment_status(): void
    {
        // SQLite ignores string lengths, so read the length the latest migration asks for.
        $migration = file_get_contents(database_path('migrations/2026_12_21_000001_widen_payments_status_column.php'));
        preg_match("/string\('status', (\d+)\)/", $migration, $match);

        foreach (PaymentStatus::cases() as $status) {
            $this->assertLessThanOrEqual((int) $match[1], strlen($status->value), $status->value);
        }
    }

    public function test_database_errors_never_reach_the_caller(): void
    {
        $responder = new class
        {
            use ApiResponse;

            public function respond(string $message): JsonResponse
            {
                return $this->error($message, 404);
            }
        };

        $response = $responder->respond("SQLSTATE[22001]: Data too long for column 'status' (SQL: update `payments`)");

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('payments', $response->getContent());
        $this->assertSame('Order not found.', $responder->respond('Order not found.')->getData()->message);
    }
}
