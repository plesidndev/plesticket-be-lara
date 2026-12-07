<?php

namespace App\Repositories;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class PaymentRepository implements PaymentRepositoryInterface
{
    public function create(array $data): Payment
    {
        return Payment::create($data);
    }

    public function update(Payment $payment, array $data): Payment
    {
        $payment->update($data);

        return $payment->fresh();
    }

    public function findByReferenceId(string $referenceId): ?Payment
    {
        return Payment::with('order')->where('reference_id', $referenceId)->first();
    }

    public function findActiveForOrder(string $orderId): ?Payment
    {
        return Payment::where('order_id', $orderId)
            ->where('status', PaymentStatus::Pending)
            ->where(fn($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')
            ->first();
    }

    public function pendingForOrder(string $orderId): Collection
    {
        return Payment::where('order_id', $orderId)
            ->where('status', PaymentStatus::Pending)
            ->get();
    }

    public function latestManualForOrder(string $orderId): ?Payment
    {
        return Payment::where('order_id', $orderId)
            ->where('provider', PaymentProvider::Manual->value)
            ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::AwaitingVerification->value])
            ->orderByDesc('created_at')
            ->first();
    }

    public function findManual(string $id): ?Payment
    {
        return Payment::with(['order.buyer', 'order.event', 'verifier'])
            ->where('provider', PaymentProvider::Manual->value)
            ->find($id);
    }

    public function lockById(string $id): ?Payment
    {
        return Payment::whereKey($id)->lockForUpdate()->first();
    }

    public function paginateManual(int $perPage, array $filters = []): LengthAwarePaginator
    {
        $status = $filters['status'] ?? PaymentStatus::AwaitingVerification->value;

        return Payment::with(['order.buyer', 'order.event', 'verifier'])
            ->where('provider', PaymentProvider::Manual->value)
            // A pending manual payment has no proof yet — nothing to review.
            ->whereNotNull('proof_path')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($filters['search'] ?? null, function ($q, string $search) {
                $q->whereHas('order', function ($order) use ($search) {
                    $order->where('order_number', 'like', "%{$search}%")
                        ->orWhere('buyer_name', 'like', "%{$search}%")
                        ->orWhereHas('buyer', fn ($b) => $b->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            // Oldest proof first: the queue is worked in the order buyers waited.
            ->orderBy('proof_uploaded_at')
            ->paginate(min(max($perPage, 1), 100));
    }
}
