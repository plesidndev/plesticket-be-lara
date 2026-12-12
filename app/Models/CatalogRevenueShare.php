<?php

namespace App\Models;

use App\Casts\DecimalString;
use Illuminate\Database\Eloquent\Model;

class CatalogRevenueShare extends Model
{
    public const DEFAULT_SCOPE_ID = '*';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['share_pct' => DecimalString::class.':2'];
    }
}
