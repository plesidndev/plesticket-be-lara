<?php

namespace App\Models;

use App\Casts\DecimalString;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CatalogReportImport extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'total_gross' => DecimalString::class, 'total_net' => DecimalString::class, 'summary_net' => DecimalString::class,
            'accounted_month' => 'date:Y-m-d', 'store_totals' => 'array', 'posted_at' => 'datetime',
            'row_count' => 'integer', 'matched_count' => 'integer', 'unmatched_count' => 'integer', 'ignored_count' => 'integer',
        ];
    }
}
