<?php

namespace App\Models;

use App\Casts\DecimalString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogWithdrawal extends Model
{
    use HasUuids;

    public const OPEN = ['requested', 'processing'];

    protected $guarded = ['id'];

    protected $hidden = ['account_number', 'proof_path'];

    protected function casts(): array
    {
        return [
            'amount' => DecimalString::class.':2', 'amount_idr' => DecimalString::class.':2', 'exchange_rate' => DecimalString::class,
            'account_number' => 'encrypted', 'processed_at' => 'datetime', 'paid_at' => 'datetime', 'rejected_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
