<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\RejectTransferRequest;
use App\Http\Resources\AdminTransferResource;
use App\Models\Payment;
use App\Services\AuditLogger;
use App\Services\PaymentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The review queue for manual bank transfers: staff open the buyer's proof,
 * check the account's mutations, then approve (tickets are issued) or reject
 * (the buyer may transfer and upload again).
 */
class AdminTransferController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PaymentService $service, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:all,awaiting_verification,paid,rejected'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $paginator = $this->service->listTransfers(
            (int) $request->query('limit', 15),
            $request->only(['status', 'search']),
        );

        return $this->paginated('Transfers retrieved.', AdminTransferResource::collection($paginator), $paginator);
    }

    public function show(string $id): JsonResponse
    {
        try {
            $payment = $this->service->findTransfer($id);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }

        return $this->success('Transfer retrieved.', new AdminTransferResource($payment));
    }

    public function proof(string $id): StreamedResponse|JsonResponse
    {
        try {
            $proof = $this->service->transferProof($id);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }

        // Inline so the console can preview it; never cached, it carries bank details.
        return Storage::disk($proof['disk'])->response($proof['path'], $proof['name'], [
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approve(string $id): JsonResponse
    {
        try {
            $payment = $this->service->approveTransfer($id, auth('api')->id());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422, ['transfer' => [$e->getMessage()]]);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }

        $this->record('transfer.approved', $payment);

        $message = $payment->requires_refund
            ? 'Transfer confirmed, but the order was already paid or released — it is in the refund queue.'
            : 'Transfer confirmed. Tickets have been issued.';

        return $this->success($message, new AdminTransferResource($payment));
    }

    public function reject(RejectTransferRequest $request, string $id): JsonResponse
    {
        try {
            $payment = $this->service->rejectTransfer($id, auth('api')->id(), $request->validated()['reason']);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422, ['transfer' => [$e->getMessage()]]);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }

        $this->record('transfer.rejected', $payment, ['reason' => $payment->rejection_reason]);

        return $this->success('Transfer rejected.', new AdminTransferResource($payment));
    }

    /** @param  array<string, mixed>  $extra */
    private function record(string $action, Payment $payment, array $extra = []): void
    {
        $this->audit->record($action, 'order', $payment->order?->order_number, $payment->order?->buyer?->name ?? $payment->order?->buyer_name, [
            'payment_reference' => $payment->reference_id,
            'amount'            => (float) $payment->amount,
            'requires_refund'   => (bool) $payment->requires_refund,
            ...$extra,
        ]);
    }
}
