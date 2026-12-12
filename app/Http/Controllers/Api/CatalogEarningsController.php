<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Catalog\Revenue\CatalogEarningsService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in creator's own revenue. Every query is scoped to them. */
class CatalogEarningsController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly CatalogEarningsService $earnings) {}

    public function balance(): JsonResponse
    {
        return $this->success('Balance retrieved.', ['balance' => $this->earnings->balance(auth('api')->id()), 'currency' => 'USD']);
    }

    public function ledger(Request $request): JsonResponse
    {
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        [$page, $rows] = $this->earnings->ledger(auth('api')->id(), (int) ($data['limit'] ?? 20));

        return $this->paginated('Ledger retrieved.', $rows, $page);
    }

    public function monthly(): JsonResponse
    {
        return $this->success('Monthly earnings retrieved.', ['currency' => 'USD', 'months' => $this->earnings->monthly(auth('api')->id())]);
    }

    public function stats(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m'],
            'to' => ['sometimes', 'date_format:Y-m', 'after_or_equal:from'],
            'release_id' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'between:1,'.CatalogEarningsService::MAX_LIMIT],
        ]);
        $filters = [
            'from' => isset($data['from']) ? $data['from'].'-01' : null,
            'to' => isset($data['to']) ? $data['to'].'-01' : null,
            'release_id' => $data['release_id'] ?? null,
        ];

        return $this->success('Statistics retrieved.', ['currency' => 'USD', ...$this->earnings->stats(auth('api')->id(), $filters, (int) ($data['limit'] ?? CatalogEarningsService::DEFAULT_LIMIT))]);
    }
}
