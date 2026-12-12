<?php

namespace App\Models;

use App\Casts\DecimalString;
use Illuminate\Database\Eloquent\Model;

class CatalogRevenueLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['gross' => DecimalString::class, 'net' => DecimalString::class, 'fees' => DecimalString::class, 'onerpm_share_pct' => DecimalString::class, 'artist_net' => DecimalString::class, 'share_pct' => DecimalString::class.':2', 'transaction_month' => 'date:Y-m-d', 'accounted_date' => 'date:Y-m-d', 'quantity' => 'integer', 'creations' => 'integer', 'views' => 'integer', 'row_number' => 'integer'];
    }
}
