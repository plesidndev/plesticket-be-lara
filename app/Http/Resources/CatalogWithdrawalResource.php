<?php

namespace App\Http\Resources;

use App\Models\CatalogWithdrawal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CatalogWithdrawal */
class CatalogWithdrawalResource extends JsonResource
{
    private bool $forAdmin = false;

    private bool $detail = false;

    /** Admins see who asked; only the admin detail carries the full account number. */
    public function forAdmin(bool $detail = false): static
    {
        $this->forAdmin = true;
        $this->detail = $detail;

        return $this;
    }

    public static function mask(string $accountNumber): string
    {
        return '•••• '.substr($accountNumber, -4);
    }

    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'method' => $this->method,
            'bank_name' => $this->bank_name,
            'account_holder' => $this->account_holder,
            'account_number_masked' => self::mask($this->account_number),
            'reason' => $this->reason,
            'exchange_rate' => $this->exchange_rate,
            'amount_idr' => $this->amount_idr,
            'has_proof' => $this->status === 'paid' && $this->proof_path !== null,
            'requested_at' => $this->created_at?->toIso8601String(),
            'processed_at' => $this->processed_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
        ];
        if ($this->forAdmin) {
            $data['owner'] = ['id' => $this->owner_id, 'name' => $this->owner?->name, 'email' => $this->owner?->email];
        }
        if ($this->detail) {
            $data['account_number'] = $this->account_number;
        }

        return $data;
    }
}
