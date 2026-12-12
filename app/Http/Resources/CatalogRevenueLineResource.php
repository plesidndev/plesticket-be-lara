<?php

namespace App\Http\Resources;

use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Admin view of a report row: includes Gross, fees and the ONErpm share, which creators never see. */
class CatalogRevenueLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $money = fn (mixed $value): ?string => $value === null ? null : Decimal::parse($value);

        return [
            'id' => $this->id, 'row_number' => $this->row_number,
            'release_id' => $this->release_id, 'track_id' => $this->track_id, 'owner_id' => $this->owner_id, 'match_method' => $this->match_method,
            'upc' => $this->upc, 'isrc' => $this->isrc, 'album_title' => $this->album_title, 'track_title' => $this->track_title,
            'product_type' => $this->product_type, 'store' => $this->store, 'territory' => $this->territory, 'sale_type' => $this->sale_type,
            'transaction_month' => $this->transaction_month->format('Y-m'), 'accounted_date' => $this->accounted_date->format('Y-m-d'),
            'gross' => $money($this->gross), 'net' => $money($this->net), 'fees' => $money($this->fees), 'onerpm_share_pct' => $money($this->onerpm_share_pct),
            'quantity' => $this->quantity, 'creations' => $this->creations, 'views' => $this->views,
            'share_pct' => $this->share_pct === null ? null : Decimal::ledger((string) $this->share_pct), 'artist_net' => $money($this->artist_net),
        ];
    }
}
