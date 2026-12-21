<?php

namespace App\Http\Resources;

use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CatalogRevenueShareResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'label' => $this->label,
            'scope' => $this->scope, 'scope_id' => $this->scope === 'default' ? null : $this->scope_id,
            'share_pct' => Decimal::ledger((string) $this->share_pct), 'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
