<?php

namespace App\Services\Catalog\Revenue;

use App\Models\CatalogPayoutMethod;
use App\Models\CatalogWithdrawal;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use App\Repositories\Contracts\CatalogWithdrawalRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Withdrawals of a creator's balance. Asking for one reserves the money at once with a negative ledger
 * entry; rejecting it adds the reversing entry. The ledger itself is never changed.
 */
class WithdrawalService
{
    private const MINIMUM = 'withdrawal_minimum';

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CatalogWithdrawalRepositoryInterface $withdrawals,
        private readonly CatalogRevenueRepositoryInterface $revenue,
    ) {}

    public function minimum(): string
    {
        return Decimal::ledger($this->withdrawals->setting(self::MINIMUM) ?? (string) config('catalog.withdrawals.default_minimum'));
    }

    public function setMinimum(string $amount, int $adminId): void
    {
        $this->withdrawals->saveSetting(self::MINIMUM, Decimal::ledger($amount), $adminId);
    }

    public function payoutMethod(int $ownerId): ?CatalogPayoutMethod
    {
        return $this->withdrawals->payoutMethod($ownerId);
    }

    public function savePayoutMethod(int $ownerId, array $data): CatalogPayoutMethod
    {
        return DB::transaction(fn () => $this->withdrawals->savePayoutMethod($ownerId, ['method' => 'bank', ...$data]));
    }

    /**
     * What the creator can do right now, and why not.
     *
     * @return array{balance: string, minimum: string, has_open: bool, has_payout_method: bool, can_request: bool, blocked_reason: ?string}
     */
    public function context(int $ownerId): array
    {
        return $this->revenue->inSnapshot(function () use ($ownerId) {
            $balance = $this->balance($ownerId);
            $minimum = $this->minimum();
            $open = $this->withdrawals->hasOpen($ownerId);
            $method = $this->withdrawals->payoutMethod($ownerId) !== null;
            $reason = match (true) {
                $open => 'open_request',
                Decimal::compare($balance, $minimum) < 0 => 'below_minimum',
                ! $method => 'no_payout_method',
                default => null,
            };

            return ['balance' => $balance, 'minimum' => $minimum, 'has_open' => $open, 'has_payout_method' => $method, 'can_request' => $reason === null, 'blocked_reason' => $reason];
        });
    }

    public function request(int $ownerId, string $amount, string $requestKey): CatalogWithdrawal
    {
        $amount = Decimal::ledger($amount);
        try {
            return DB::transaction(function () use ($ownerId, $amount, $requestKey) {
                // Everything below is read after the lock, so it sees every earlier request of this account.
                $this->withdrawals->lockAccount($ownerId);
                if ($earlier = $this->withdrawals->findByRequestKey($ownerId, $requestKey)) {
                    if (Decimal::compare($earlier->amount, $amount) !== 0) {
                        throw new ConflictHttpException('This submission was already used for another amount.');
                    }

                    return $earlier;
                }
                $method = $this->withdrawals->payoutMethod($ownerId)
                    ?? throw ValidationException::withMessages(['payout_method' => 'Add your bank details first.']);
                if ($this->withdrawals->hasOpen($ownerId)) {
                    throw new ConflictHttpException('A withdrawal is already being processed.');
                }
                $minimum = $this->minimum();
                if (Decimal::compare($amount, $minimum) < 0) {
                    throw ValidationException::withMessages(['amount' => "The minimum withdrawal is USD {$minimum}."]);
                }
                if (Decimal::compare($amount, $this->balance($ownerId)) > 0) {
                    throw ValidationException::withMessages(['amount' => 'The amount is larger than your balance.']);
                }
                $entry = $this->withdrawals->addLedgerEntry([
                    'owner_id' => $ownerId, 'type' => 'withdrawal', 'amount' => Decimal::ledger(Decimal::negate($amount)), 'currency' => 'USD',
                    'reference_month' => now()->startOfMonth()->toDateString(), 'description' => 'Withdrawal', 'created_by' => $ownerId,
                ]);

                return $this->withdrawals->create([
                    'owner_id' => $ownerId, 'request_key' => $requestKey, 'amount' => $amount, 'currency' => 'USD', 'status' => 'requested',
                    'method' => $method->method, 'bank_name' => $method->bank_name, 'account_number' => $method->account_number,
                    'account_holder' => $method->account_holder, 'ledger_entry_id' => $entry->id,
                ]);
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('A withdrawal is already being processed.');
        }
    }

    public function list(array $filters): LengthAwarePaginator
    {
        return $this->withdrawals->paginate($filters);
    }

    public function find(string $id, ?int $ownerId = null): CatalogWithdrawal
    {
        return $this->withdrawals->find($id, $ownerId) ?? throw new ModelNotFoundException('Withdrawal not found.');
    }

    public function process(string $id, int $adminId): CatalogWithdrawal
    {
        return $this->transition($id, ['requested'], fn (CatalogWithdrawal $withdrawal) => $this->withdrawals->update($withdrawal, [
            'status' => 'processing', 'processed_by' => $adminId, 'processed_at' => now(),
        ]));
    }

    public function reject(string $id, int $adminId, string $reason): CatalogWithdrawal
    {
        return $this->transition($id, ['requested', 'processing'], function (CatalogWithdrawal $withdrawal) use ($adminId, $reason) {
            try {
                // `reverses_id` is unique, so the money can only be given back once.
                $this->withdrawals->addLedgerEntry([
                    'owner_id' => $withdrawal->owner_id, 'type' => 'reversal', 'amount' => $withdrawal->amount, 'currency' => $withdrawal->currency,
                    'reference_month' => now()->startOfMonth()->toDateString(), 'description' => 'Withdrawal rejected', 'created_by' => $adminId,
                    'reverses_id' => $withdrawal->ledger_entry_id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ConflictHttpException('This withdrawal has already been returned to the balance.');
            }

            return $this->withdrawals->update($withdrawal, ['status' => 'rejected', 'reason' => $reason, 'processed_by' => $adminId, 'rejected_at' => now()]);
        });
    }

    public function markPaid(string $id, int $adminId, string $exchangeRate, UploadedFile $proof): CatalogWithdrawal
    {
        $disk = (string) config('catalog.disk');
        $path = 'withdrawal-proofs/'.Str::uuid().'.'.strtolower($proof->getClientOriginalExtension());
        try {
            return $this->transition($id, ['processing'], function (CatalogWithdrawal $withdrawal) use ($adminId, $exchangeRate, $proof, $disk, $path) {
                $rate = Decimal::parse($exchangeRate);
                $idr = Decimal::ledger(Decimal::mul($withdrawal->amount, $rate));
                if (! Decimal::fits($idr, 18)) {
                    throw ValidationException::withMessages(['exchange_rate' => 'The rupiah amount is too large.']);
                }
                if (! Storage::disk($disk)->putFileAs(dirname($path), $proof, basename($path), ['visibility' => 'private'])) {
                    throw new \RuntimeException('The transfer proof could not be stored.');
                }

                return $this->withdrawals->update($withdrawal, [
                    'status' => 'paid', 'exchange_rate' => $rate, 'amount_idr' => $idr, 'proof_path' => $path,
                    'proof_name' => mb_substr(preg_replace('/[\x00-\x1F\x7F"]/', '', basename(str_replace('\\', '/', $proof->getClientOriginalName()))) ?? 'proof', 0, 200),
                    'proof_mime' => (string) $proof->getMimeType(), 'processed_by' => $adminId, 'paid_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }
    }

    /** The proof of a paid withdrawal; `$ownerId` limits it to that account. */
    public function proof(string $id, ?int $ownerId = null): StreamedResponse
    {
        $withdrawal = $this->find($id, $ownerId);
        $disk = Storage::disk((string) config('catalog.disk'));
        if ($withdrawal->status !== 'paid' || $withdrawal->proof_path === null || ! $disk->exists($withdrawal->proof_path)) {
            throw new ModelNotFoundException('There is no transfer proof.');
        }

        return $disk->download($withdrawal->proof_path, $withdrawal->proof_name, ['Content-Type' => $withdrawal->proof_mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @param list<string> $from */
    private function transition(string $id, array $from, callable $apply): CatalogWithdrawal
    {
        $ownerId = $this->find($id)->owner_id;

        return DB::transaction(function () use ($id, $ownerId, $from, $apply) {
            $this->withdrawals->lockAccount($ownerId);
            $withdrawal = $this->withdrawals->find($id, null, true) ?? throw new ModelNotFoundException('Withdrawal not found.');
            if (! in_array($withdrawal->status, $from, true)) {
                throw new ConflictHttpException("This withdrawal is {$withdrawal->status}; refresh before continuing.");
            }

            return $apply($withdrawal);
        }, self::ATTEMPTS);
    }

    private function balance(int $ownerId): string
    {
        $sum = '0';
        $this->revenue->eachLedgerAmount($ownerId, null, function ($entry) use (&$sum) {
            $sum = Decimal::add($sum, $entry->amount);
        });

        return Decimal::ledger($sum);
    }
}
