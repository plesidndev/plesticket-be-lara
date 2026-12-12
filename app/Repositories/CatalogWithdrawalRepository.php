<?php

namespace App\Repositories;

use App\Models\CatalogLedgerEntry;
use App\Models\CatalogPayoutMethod;
use App\Models\CatalogRevenueSetting;
use App\Models\CatalogWithdrawal;
use App\Repositories\Contracts\CatalogWithdrawalRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class CatalogWithdrawalRepository implements CatalogWithdrawalRepositoryInterface
{
    public function lockAccount(int $ownerId): void
    {
        // Serializes withdrawals of one account, so two requests cannot both spend the same balance.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['catalog_withdrawal:'.$ownerId]);
        }
    }

    public function payoutMethod(int $ownerId): ?CatalogPayoutMethod
    {
        return CatalogPayoutMethod::where('owner_id', $ownerId)->first();
    }

    public function savePayoutMethod(int $ownerId, array $data): CatalogPayoutMethod
    {
        return CatalogPayoutMethod::updateOrCreate(['owner_id' => $ownerId], $data);
    }

    public function setting(string $key): ?string
    {
        return CatalogRevenueSetting::find($key)?->value;
    }

    public function saveSetting(string $key, string $value, int $userId): void
    {
        CatalogRevenueSetting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
    }

    public function hasOpen(int $ownerId): bool
    {
        return CatalogWithdrawal::where('owner_id', $ownerId)->whereIn('status', CatalogWithdrawal::OPEN)->exists();
    }

    public function findByRequestKey(int $ownerId, string $requestKey): ?CatalogWithdrawal
    {
        return CatalogWithdrawal::where('owner_id', $ownerId)->where('request_key', $requestKey)->first();
    }

    public function create(array $data): CatalogWithdrawal
    {
        return CatalogWithdrawal::create($data);
    }

    public function find(string $id, ?int $ownerId = null, bool $lock = false): ?CatalogWithdrawal
    {
        return CatalogWithdrawal::whereKey($id)->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function update(CatalogWithdrawal $withdrawal, array $data): CatalogWithdrawal
    {
        $withdrawal->update($data);

        return $withdrawal;
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        return CatalogWithdrawal::query()->with('owner:id,name,email')
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['owner_id'] ?? null, fn ($query, $owner) => $query->where('owner_id', $owner))
            ->when($filters['q'] ?? null, function ($query, $term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $query->whereHas('owner', fn ($owner) => $owner->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])->orWhereRaw("LOWER(email) LIKE ? ESCAPE '\\'", [$like]));
            })
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($filters['limit'] ?? 20);
    }

    public function addLedgerEntry(array $data): CatalogLedgerEntry
    {
        return CatalogLedgerEntry::create($data);
    }
}
