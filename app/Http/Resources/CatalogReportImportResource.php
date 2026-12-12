<?php

namespace App\Http\Resources;

use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CatalogReportImportResource extends JsonResource
{
    private ?array $blockers = null;

    private bool $detailed = false;

    /** Attach the reasons a preview cannot be posted (null for an import that is no longer a preview). */
    public function withBlockers(?array $blockers): static
    {
        $this->blockers = $blockers;
        $this->detailed = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $money = fn (mixed $value): ?string => $value === null ? null : Decimal::parse($value);
        $data = [
            'id' => $this->id, 'accounted_month' => $this->accounted_month->format('Y-m'), 'original_name' => $this->original_name,
            'status' => $this->status, 'row_count' => $this->row_count,
            'total_gross' => $money($this->total_gross), 'total_net' => $money($this->total_net),
            'summary_net' => $money($this->summary_net), 'summary_net_source' => $this->summary_net_source,
            'difference' => $this->summary_net === null ? null : Decimal::sub($money($this->total_net), $money($this->summary_net)),
            'matched_count' => $this->matched_count, 'unmatched_count' => $this->unmatched_count, 'ignored_count' => $this->ignored_count,
            'store_totals' => $this->store_totals ?? [],
            'uploaded_by' => $this->uploaded_by, 'posted_by' => $this->posted_by,
            'posted_at' => $this->posted_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
        if ($this->detailed) {
            $data['blockers'] = $this->blockers === null ? null : (object) $this->blockers;
            $data['ready_to_post'] = $this->status === 'previewed' && $this->blockers === [];
        }

        return $data;
    }
}
