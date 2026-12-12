<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogWithdrawalResource;
use App\Models\CatalogPayoutMethod;
use App\Services\Catalog\Revenue\WithdrawalService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The signed-in creator's own payout details and withdrawals. Every lookup is scoped to them. */
class CatalogWithdrawalController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly WithdrawalService $withdrawals) {}

    public function context(): JsonResponse
    {
        $owner = auth('api')->id();

        return $this->success('Withdrawal details retrieved.', [
            'currency' => 'USD', ...$this->withdrawals->context($owner), 'payout_method' => $this->payoutMethod($this->withdrawals->payoutMethod($owner)),
        ]);
    }

    public function savePayoutMethod(Request $request): JsonResponse
    {
        if (is_string($request->input('account_number'))) {
            $request->merge(['account_number' => preg_replace('/[\s-]+/', '', $request->input('account_number'))]);
        }
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'regex:/\A[0-9]{5,34}\z/'],
            'account_holder' => ['required', 'string', 'max:150'],
        ]);

        return $this->success('Payout method saved.', $this->payoutMethod($this->withdrawals->savePayoutMethod(auth('api')->id(), $data)));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $this->withdrawals->list(['owner_id' => auth('api')->id(), 'limit' => (int) ($data['limit'] ?? 20)]);

        return $this->paginated('Withdrawals retrieved.', CatalogWithdrawalResource::collection($page->items())->resolve(), $page);
    }

    public function store(Request $request): JsonResponse
    {
        // A JSON number is refused: it would already have been read as a float.
        $data = $request->validate([
            'amount' => ['required', 'string', 'regex:/\A\d{1,12}(\.\d{1,2})?\z/'],
            'request_key' => ['required', 'uuid'],
        ]);
        $withdrawal = $this->withdrawals->request(auth('api')->id(), $data['amount'], strtolower($data['request_key']));

        return $this->success('Withdrawal requested.', CatalogWithdrawalResource::make($withdrawal)->resolve(), $withdrawal->wasRecentlyCreated ? 201 : 200);
    }

    public function proof(string $withdrawal): StreamedResponse
    {
        return $this->withdrawals->proof($withdrawal, auth('api')->id());
    }

    private function payoutMethod(?CatalogPayoutMethod $method): ?array
    {
        return $method === null ? null : [
            'method' => $method->method, 'bank_name' => $method->bank_name, 'account_holder' => $method->account_holder,
            'account_number_masked' => CatalogWithdrawalResource::mask($method->account_number),
        ];
    }
}
