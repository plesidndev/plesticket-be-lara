<?php

namespace App\Repositories\Contracts;

use App\Models\CatalogLedgerEntry;
use App\Models\CatalogPayoutMethod;
use App\Models\CatalogWithdrawal;
use Illuminate\Pagination\LengthAwarePaginator;

interface CatalogWithdrawalRepositoryInterface
{
    /** Hold a lock for one account until the current transaction ends. */
    public function lockAccount(int $ownerId): void;

    public function payoutMethod(int $ownerId): ?CatalogPayoutMethod;

    public function savePayoutMethod(int $ownerId, array $data): CatalogPayoutMethod;

    public function setting(string $key): ?string;

    public function saveSetting(string $key, string $value, int $userId): void;

    public function hasOpen(int $ownerId): bool;

    public function findByRequestKey(int $ownerId, string $requestKey): ?CatalogWithdrawal;

    public function create(array $data): CatalogWithdrawal;

    public function find(string $id, ?int $ownerId = null, bool $lock = false): ?CatalogWithdrawal;

    public function update(CatalogWithdrawal $withdrawal, array $data): CatalogWithdrawal;

    /** @param array{status?: ?string, q?: ?string, owner_id?: ?int, limit?: ?int} $filters */
    public function paginate(array $filters): LengthAwarePaginator;

    public function addLedgerEntry(array $data): CatalogLedgerEntry;
}
