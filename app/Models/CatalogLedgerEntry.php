<?php

namespace App\Models;

use App\Casts\DecimalString;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** An append-only ledger row: a mistake is corrected with a reversal, never by changing or removing an entry. */
class CatalogLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Ledger entries cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['amount' => DecimalString::class.':2', 'reference_month' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }
}
