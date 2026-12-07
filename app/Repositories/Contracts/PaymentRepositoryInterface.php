<?php

namespace App\Repositories\Contracts;

use App\Models\Payment;

interface PaymentRepositoryInterface
{
    public function create(array $data): Payment;

    public function update(Payment $payment, array $data): Payment;

    public function findByReferenceId(string $referenceId): ?Payment;

    /** The most recent unpaid, unexpired payment on an order, if any. */
    public function findActiveForOrder(string $orderId): ?Payment;

    /** @return \Illuminate\Database\Eloquent\Collection<int, Payment> */
    public function pendingForOrder(string $orderId): \Illuminate\Database\Eloquent\Collection;

    /** The latest manual-transfer payment on an order still taking a proof. */
    public function latestManualForOrder(string $orderId): ?Payment;

    /** A manual-transfer payment, with its order, buyer and verifier. */
    public function findManual(string $id): ?Payment;

    /** Row-locked re-read, for use inside a transaction. */
    public function lockById(string $id): ?Payment;

    /**
     * Manual transfers for the console review queue.
     *
     * @param  array<string, mixed>  $filters  status, search (order number / buyer)
     */
    public function paginateManual(int $perPage, array $filters = []): \Illuminate\Contracts\Pagination\LengthAwarePaginator;
}
