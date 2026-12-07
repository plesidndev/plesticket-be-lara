<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use App\Services\Payments\Data\PaymentMethod;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentMethodCatalog;
use App\Services\Payments\Data\WebhookEvent;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class PaymentService
{
    public function __construct(
        private readonly PaymentRepositoryInterface $payments,
        private readonly PaymentGatewayManager      $gateways,
        private readonly PaymentMethodCatalog       $catalog,
        private readonly OrderService               $orders,
    ) {}

    /** @return Collection<int, array> */
    public function availableMethods(): Collection
    {
        return $this->catalog->groupedByType();
    }

    /**
     * Creates a charge for an order and returns the payment instruction.
     *
     * Re-requesting a payment while one is still live returns the existing
     * record rather than charging twice — a buyer refreshing checkout must not
     * end up with two QR codes for one order.
     */
    public function createForOrder(string $orderNumber, int $buyerId, string $methodCode): Payment
    {
        if ($this->catalog->find($methodCode)?->provider !== PaymentProvider::Bri) {
            return $this->createForOrderUnlocked($orderNumber, $buyerId, $methodCode);
        }

        // Keep the lock outside a database transaction: bank requests must not
        // roll back the persistent identifiers used for timeout reconciliation.
        try {
            return Cache::lock('bri:checkout:'.$orderNumber, max(120, (int) config('bri.timeout', 9) * 4 + 30))
                ->block(10, fn () => $this->createForOrderUnlocked($orderNumber, $buyerId, $methodCode));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw new PaymentGatewayException('Another checkout request is processing. Please try again shortly.');
        }
    }

    private function createForOrderUnlocked(string $orderNumber, int $buyerId, string $methodCode): Payment
    {
        $order = $this->orders->findByOrderNumber($orderNumber, $buyerId);

        // Throws if already paid/cancelled, and expires a lapsed order.
        $this->orders->assertPayable($order);

        // The buyer has told us they transferred. Opening another instrument
        // now invites paying twice for one order.
        if ($order->hasTransferUnderReview()) {
            throw new InvalidArgumentException('Your transfer proof is being verified. Please wait for our team to confirm it.');
        }

        $method = $this->resolveMethod($methodCode, (float) $order->total_price);

        $existing = $this->payments->findActiveForOrder($order->id);

        if ($existing) {
            if (($existing->provider_payload['uncertain'] ?? false) === true) {
                throw new PaymentGatewayException('Payment status at BRI is uncertain. Reconcile this attempt before creating another charge.');
            }
            // Same method: hand back the live instruction rather than charging
            // twice — a buyer refreshing checkout must not get a second QR.
            if ($existing->method_code === $method->code) {
                return $existing;
            }

            // Different method: the buyer switched. Retire the old charge first
            // so an order never has two payable instruments open at once.
            $this->supersede($existing);
        }

        return $this->charge($order, $method);
    }

    /**
     * Retires a charge the buyer has moved away from.
     *
     * Cancelling locally is the part that must not fail, so a provider that
     * cannot retract its charge (Xendit dynamic QR codes, for one) never blocks
     * the switch. The remaining exposure — the buyer paying the abandoned QR
     * anyway — is caught in settle(), which honours the money rather than
     * dropping it.
     */
    private function supersede(Payment $payment): void
    {
        try {
            $this->gateways->for($payment->provider)->voidCharge($payment);
        } catch (\Throwable $e) {
            Log::warning('Could not retract a superseded charge at the provider.', [
                'reference_id' => $payment->reference_id,
                'method_code'  => $payment->method_code,
                'error'        => $e->getMessage(),
            ]);
        }

        $this->payments->update($payment, ['status' => PaymentStatus::Cancelled]);
    }

    private function resolveMethod(string $code, float $amount): PaymentMethod
    {
        $method = $this->catalog->find($code);

        if (! $method) {
            throw new RuntimeException("Payment method \"{$code}\" not found.");
        }

        if (! $method->enabled) {
            throw new InvalidArgumentException("Payment method \"{$method->name}\" is not available yet.");
        }

        if (! $method->supportsAmount($amount)) {
            throw new InvalidArgumentException(
                "{$method->name} does not accept this order amount."
            );
        }

        return $method;
    }

    private function charge(Order $order, PaymentMethod $method): Payment
    {
        $window = now()->addMinutes((int) config('payments.expiry_minutes', 30));

        // A transfer plus a proof upload takes longer than scanning a QR, so
        // the order's quota hold is stretched to cover it. Never shortened.
        if ($method->provider === PaymentProvider::Manual) {
            $window = now()->addMinutes((int) config('payments.manual_transfer.expiry_minutes', 60));

            if (! $order->expires_at || $order->expires_at->lt($window)) {
                $order = $this->orders->holdUntil($order, $window);
            }
        }

        // The payment can never outlive the order's quota hold.
        $expiresAt = collect([$window, $order->expires_at])->filter()->min();

        $payment = $this->payments->create([
            'order_id'     => $order->id,
            'reference_id' => $this->generateReferenceId($order),
            'provider'     => $method->provider,
            'method_code'  => $method->code,
            'type'         => $method->type,
            'status'       => PaymentStatus::Pending,
            'amount'       => $order->total_price,
            'expires_at'   => $expiresAt,
        ]);

        $payment->setRelation('order', $order);

        try {
            $result = $this->gateways->for($method->provider)->createCharge($payment, $method);
        } catch (PaymentGatewayException $e) {
            // A fast bank callback may have settled the payment before a
            // delayed create response failed. Never demote that confirmation.
            $current = $payment->fresh();
            if ($current?->status === PaymentStatus::Paid) {
                return $current;
            }
            // Definite failures can be retried. Uncertain bank responses retain
            // the attempt and its identifiers until reconciliation succeeds.
            $this->payments->update($payment, [
                'status' => ($e->context['uncertain'] ?? false) ? PaymentStatus::Pending : PaymentStatus::Failed,
                'provider_payload' => array_merge($payment->provider_payload ?? [], ['uncertain' => false], $e->context),
            ]);

            throw $e;
        }

        return $this->payments->update($payment, [
            'provider_reference'        => $result->providerReference,
            'provider_method_reference' => $result->providerMethodReference,
            'qr_string'                 => $result->qrString,
            'account_number'            => $result->accountNumber,
            'checkout_url'              => $result->checkoutUrl,
            'expires_at'                => $result->expiresAt ?? $payment->expires_at,
            'provider_payload'          => $result->raw,
        ]);
    }

    public function findForBuyer(string $orderNumber, int $buyerId): Payment
    {
        $order   = $this->orders->findByOrderNumber($orderNumber, $buyerId);
        $payment = $this->payments->findActiveForOrder($order->id)
            ?? $order->payments()->latest()->first();

        if (! $payment) {
            throw new RuntimeException('No payment has been started for this order.');
        }

        return $payment;
    }

    /**
     * Applies a normalised gateway callback.
     *
     * Every branch returns rather than throws: a provider retries anything it
     * does not get a 2xx for, and re-delivering a callback we have already
     * handled (or cannot match) achieves nothing.
     *
     * The returned status is what the caller records against the delivery.
     */
    public function applyWebhook(WebhookEvent $event): WebhookDeliveryStatus
    {
        $payment = $this->payments->findByReferenceId($event->referenceId);

        if (! $payment) {
            Log::warning('Payment webhook for unknown reference.', [
                'reference_id' => $event->referenceId,
            ]);

            return WebhookDeliveryStatus::Unmatched;
        }

        // A confirmation is acted on whatever state we hold locally: if the
        // buyer paid a charge we had already superseded, the money is real and
        // must not be dropped on the floor.
        if ($event->status === PaymentStatus::Paid) {
            return $this->settle($payment, $event);
        }

        // Every other outcome only means something while the charge is still
        // awaiting payment.
        if (! $payment->isPending()) {
            Log::info('Payment webhook for a charge that is no longer pending; ignoring.', [
                'reference_id' => $event->referenceId,
                'status'       => $payment->status->value,
            ]);

            return WebhookDeliveryStatus::Skipped;
        }

        $this->payments->update($payment, [
            'status'           => $event->status,
            'provider_payload' => $event->raw,
        ]);

        // A charge can lapse while its order still has time on the clock — the
        // buyer may simply pick another method. Only release the seats once the
        // order's own hold has run out.
        if ($payment->order && $payment->order->isExpired()) {
            $this->orders->expire($payment->order);
        }

        return WebhookDeliveryStatus::Applied;
    }

    private function settle(Payment $payment, WebhookEvent $event): WebhookDeliveryStatus
    {
        if ($payment->status === PaymentStatus::Paid) {
            Log::info('Redelivered confirmation for an already-paid charge; ignoring.', [
                'reference_id' => $payment->reference_id,
            ]);

            return WebhookDeliveryStatus::Skipped;
        }

        // Guard against a callback that reports less than we asked for. Tickets
        // are issued only for the full amount; anything else needs a human.
        if ($event->amount !== null && $event->amount + 0.01 < (float) $payment->amount) {
            Log::error('Payment webhook reported an underpayment.', [
                'reference_id' => $payment->reference_id,
                'expected'     => (float) $payment->amount,
                'received'     => $event->amount,
            ]);

            $this->payments->update($payment, [
                'status'           => PaymentStatus::Failed,
                'provider_payload' => $event->raw,
            ]);

            return WebhookDeliveryStatus::Applied;
        }

        if ($payment->status === PaymentStatus::Cancelled) {
            Log::warning('A superseded charge was paid anyway.', [
                'reference_id' => $payment->reference_id,
                'method_code'  => $payment->method_code,
            ]);
        }

        $order  = $payment->order;
        $paidAt = $event->paidAt ?? now();

        // The order is already settled — by the method the buyer switched to,
        // or by the direct pay route. This is a second, genuine payment.
        $duplicate = $order && $order->status === OrderStatus::Paid;

        // The order was released before the money landed. Its quota is back in
        // the pool and may already be sold, so issuing tickets here would
        // oversell the event. Take the money into the refund queue instead.
        $released = $order && in_array(
            $order->status,
            [OrderStatus::Expired, OrderStatus::Cancelled],
            true,
        );

        $this->payments->update($payment, [
            'status'             => PaymentStatus::Paid,
            'paid_at'            => $paidAt,
            'requires_refund'    => $duplicate || $released,
            'provider_reference' => $event->providerReference ?? $payment->provider_reference,
            'provider_payload'   => $event->raw,
        ]);

        if ($duplicate) {
            Log::critical('Order paid twice — refund required.', [
                'order_number' => $order->order_number,
                'reference_id' => $payment->reference_id,
                'amount'       => (float) $payment->amount,
                'method_code'  => $payment->method_code,
            ]);

            return WebhookDeliveryStatus::Applied;
        }

        if ($released) {
            Log::critical('Payment landed on an order that was already released — refund required.', [
                'order_number' => $order->order_number,
                'order_status' => $order->status->value,
                'reference_id' => $payment->reference_id,
                'amount'       => (float) $payment->amount,
            ]);

            return WebhookDeliveryStatus::Applied;
        }

        if (! $order) {
            Log::error('Paid payment has no order attached.', [
                'reference_id' => $payment->reference_id,
            ]);

            return WebhookDeliveryStatus::Unmatched;
        }

        // Issues tickets; idempotent, so a duplicate callback is harmless.
        $this->orders->markPaid($order, $payment->method_code, $paidAt);

        return WebhookDeliveryStatus::Applied;
    }

    /**
     * Marks any still-pending charges on an order as expired.
     *
     * No provider call: a charge on a lapsed order has already passed its own
     * expiry at the gateway, and a batch sweep should not make one network
     * request per order.
     */
    public function expirePendingFor(Order $order): void
    {
        foreach ($this->payments->pendingForOrder($order->id) as $payment) {
            $this->payments->update($payment, ['status' => PaymentStatus::Expired]);
        }
    }

    // ---- Manual bank transfer ---------------------------------------------

    /**
     * Attaches the buyer's proof of transfer and hands the payment to staff.
     *
     * Uploading freezes the order's quota hold: the buyer may already have
     * sent money, so the sweeper must not release the seats while a human is
     * still checking the bank. Re-uploading while under review replaces the
     * proof (a wrong screenshot is common) without restarting the queue.
     */
    public function uploadTransferProof(
        string $orderNumber,
        int $buyerId,
        UploadedFile $file,
        ?string $senderName = null,
        ?string $senderBank = null,
    ): Payment {
        $order = $this->orders->findByOrderNumber($orderNumber, $buyerId);
        $this->orders->assertPayable($order);

        $payment = $this->payments->latestManualForOrder($order->id);

        if (! $payment) {
            throw new InvalidArgumentException('Choose bank transfer as the payment method before uploading a proof.');
        }

        if ($payment->isPending() && $payment->isExpired()) {
            throw new InvalidArgumentException('This transfer instruction has expired. Please start the payment again.');
        }

        $disk = (string) config('payments.manual_transfer.proof_disk', 'payment_proofs');
        $name = $payment->reference_id.'-'.Str::lower(Str::random(8)).'.'.($file->guessExtension() ?: $file->extension());
        $path = $file->storeAs($order->order_number, $name, ['disk' => $disk, 'visibility' => 'private']);

        if ($path === false) {
            throw new RuntimeException('Could not store the transfer proof. Please try again.');
        }

        $previous = $payment->hasProof() ? [$payment->proof_disk, $payment->proof_path] : null;

        try {
            $payment = DB::transaction(function () use ($order, $payment, $disk, $path, $senderName, $senderBank) {
                // Locked against the sweeper: an order it is releasing right
                // now must not also be accepted for review.
                $locked = Order::whereKey($order->id)->lockForUpdate()->first();

                if (! $locked || $locked->status !== \App\Enums\OrderStatus::PendingPayment || $locked->isExpired()) {
                    throw new InvalidArgumentException('This order can no longer be paid. Please create a new order.');
                }

                $this->orders->holdUntil($locked, null);

                return $this->payments->update($payment, [
                    'status'            => PaymentStatus::AwaitingVerification,
                    'proof_disk'        => $disk,
                    'proof_path'        => $path,
                    'proof_uploaded_at' => now(),
                    'sender_name'       => $senderName,
                    'sender_bank'       => $senderBank,
                    'expires_at'        => null,
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }

        if ($previous) {
            Storage::disk($previous[0])->delete($previous[1]);
        }

        return $payment->load('order');
    }

    /** @param  array<string, mixed>  $filters */
    public function listTransfers(int $perPage, array $filters = []): LengthAwarePaginator
    {
        return $this->payments->paginateManual($perPage, $filters);
    }

    public function findTransfer(string $id): Payment
    {
        $payment = $this->payments->findManual($id);

        if (! $payment) {
            throw new RuntimeException('Transfer not found.');
        }

        return $payment;
    }

    /**
     * Staff confirmed the money is in the account: settle the order and issue
     * tickets through the same path a gateway callback takes, so a cancelled
     * or already-paid order lands in the refund queue instead of overselling.
     */
    public function approveTransfer(string $id, int $staffId): Payment
    {
        DB::transaction(function () use ($id, $staffId) {
            $payment = $this->lockAwaitingTransfer($id);

            $this->payments->update($payment, [
                'verified_by' => $staffId,
                'verified_at' => now(),
            ]);

            $this->settle($payment->fresh('order'), new WebhookEvent(
                referenceId: $payment->reference_id,
                status:      PaymentStatus::Paid,
                paidAt:      now(),
                raw:         $payment->provider_payload ?? [],
            ));
        });

        return $this->findTransfer($id);
    }

    /**
     * Staff could not find the money. The buyer gets a fresh window to
     * transfer again and upload a new proof; if they do not, the sweeper
     * releases the seats as usual.
     */
    public function rejectTransfer(string $id, int $staffId, string $reason): Payment
    {
        DB::transaction(function () use ($id, $staffId, $reason) {
            $payment = $this->lockAwaitingTransfer($id);

            $this->payments->update($payment, [
                'status'           => PaymentStatus::Rejected,
                'verified_by'      => $staffId,
                'verified_at'      => now(),
                'rejection_reason' => $reason,
            ]);

            $order = $payment->order;

            if ($order && $order->status === \App\Enums\OrderStatus::PendingPayment) {
                $this->orders->holdUntil(
                    $order,
                    now()->addMinutes((int) config('payments.manual_transfer.expiry_minutes', 60)),
                );
            }
        });

        return $this->findTransfer($id);
    }

    /**
     * @return array{disk: string, path: string, name: string}
     */
    public function transferProof(string $id): array
    {
        $payment = $this->findTransfer($id);

        if (! $payment->hasProof() || ! Storage::disk($payment->proof_disk)->exists($payment->proof_path)) {
            throw new RuntimeException('Transfer proof not found.');
        }

        return [
            'disk' => $payment->proof_disk,
            'path' => $payment->proof_path,
            'name' => basename($payment->proof_path),
        ];
    }

    private function lockAwaitingTransfer(string $id): Payment
    {
        $this->findTransfer($id);

        // Two staff clicking at once must not both act on the same proof.
        $payment = $this->payments->lockById($id);

        if (! $payment || ! $payment->isAwaitingVerification()) {
            throw new InvalidArgumentException('This transfer is not waiting for verification.');
        }

        return $payment->load('order');
    }

    private function generateReferenceId(Order $order): string
    {
        do {
            $reference = $order->order_number.'-'.strtoupper(Str::random(6));
        } while (Payment::where('reference_id', $reference)->exists());

        return $reference;
    }
}
