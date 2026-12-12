<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogWithdrawalResource;
use App\Models\CatalogWithdrawal;
use App\Services\AuditLogger;
use App\Services\Catalog\Revenue\WithdrawalService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The withdrawal queue. Reading needs withdrawals.view; acting on money needs withdrawals.manage. */
class AdminCatalogWithdrawalController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly WithdrawalService $withdrawals, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['requested', 'processing', 'paid', 'rejected'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $this->withdrawals->list($data);
        $rows = collect($page->items())->map(fn (CatalogWithdrawal $row) => CatalogWithdrawalResource::make($row)->forAdmin()->resolve())->all();

        return $this->paginated('Withdrawals retrieved.', $rows, $page);
    }

    public function show(string $withdrawal): JsonResponse
    {
        return $this->respond('Withdrawal retrieved.', $this->withdrawals->find($withdrawal), detail: true);
    }

    public function process(string $withdrawal): JsonResponse
    {
        return $this->acted('catalog_withdrawal.processing', 'Withdrawal marked as processing.', $this->withdrawals->process($withdrawal, auth('api')->id()));
    }

    public function reject(Request $request, string $withdrawal): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->acted('catalog_withdrawal.rejected', 'Withdrawal rejected.', $this->withdrawals->reject($withdrawal, auth('api')->id(), $data['reason']));
    }

    public function paid(Request $request, string $withdrawal): JsonResponse
    {
        $data = $request->validate([
            'exchange_rate' => ['required', 'string', 'regex:/\A\d{1,9}(\.\d{1,4})?\z/', 'numeric', 'gt:0'],
            'proof' => ['required', File::types(['pdf', 'jpg', 'jpeg', 'png'])->max((int) config('catalog.withdrawals.proof_max_kb')), 'extensions:pdf,jpg,jpeg,png'],
        ]);

        return $this->acted('catalog_withdrawal.paid', 'Withdrawal marked as paid.', $this->withdrawals->markPaid($withdrawal, auth('api')->id(), (string) $data['exchange_rate'], $request->file('proof')));
    }

    public function proof(string $withdrawal): StreamedResponse
    {
        return $this->withdrawals->proof($withdrawal);
    }

    public function settings(): JsonResponse
    {
        return $this->success('Withdrawal settings retrieved.', ['currency' => 'USD', 'minimum' => $this->withdrawals->minimum()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['minimum' => ['required', 'string', 'regex:/\A\d{1,9}(\.\d{1,2})?\z/', 'numeric', 'gt:0']]);
        $this->withdrawals->setMinimum((string) $data['minimum'], auth('api')->id());
        $this->audit->record('catalog_withdrawal.minimum_changed', 'catalog_setting', 'withdrawal_minimum', 'Minimum withdrawal', ['minimum' => $this->withdrawals->minimum()]);

        return $this->settings();
    }

    private function acted(string $action, string $message, CatalogWithdrawal $withdrawal): JsonResponse
    {
        $this->audit->record($action, 'catalog_withdrawal', $withdrawal->id, $withdrawal->owner?->name, ['amount' => $withdrawal->amount, 'currency' => $withdrawal->currency]);

        return $this->respond($message, $withdrawal);
    }

    /** Only the detail read carries the full account number; actions answer with the masked one. */
    private function respond(string $message, CatalogWithdrawal $withdrawal, bool $detail = false): JsonResponse
    {
        return $this->success($message, CatalogWithdrawalResource::make($withdrawal)->forAdmin($detail)->resolve())->header('Cache-Control', 'private, no-store');
    }
}
