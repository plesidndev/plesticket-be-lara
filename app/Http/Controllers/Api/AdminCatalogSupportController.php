<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogSupportTicketResource;
use App\Models\CatalogSupportTicket;
use App\Services\Catalog\CatalogSupportService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The support queue. Reading needs support.view; replying and changing status need support.manage. */
class AdminCatalogSupportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly CatalogSupportService $tickets) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(CatalogSupportTicket::STATUSES)],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $this->tickets->list($data);
        $rows = collect($page->items())->map(fn (CatalogSupportTicket $row) => CatalogSupportTicketResource::make($row)->forAdmin()->resolve())->all();

        return $this->paginated('Tickets retrieved.', $rows, $page);
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'integer', 'min:1']]);
        [$found, $hasEarlier] = $this->tickets->thread($ticket, null, isset($data['before']) ? (int) $data['before'] : null);
        $resource = CatalogSupportTicketResource::make($found)->forAdmin()->withMessages($hasEarlier);

        return $this->success('Ticket retrieved.', $resource->resolve());
    }

    public function reply(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'max:5000']]);

        return $this->respond('Reply sent.', $this->tickets->reply($ticket, auth('api')->id(), $data['message']), 201);
    }

    public function status(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(CatalogSupportTicket::STATUSES)]]);

        return $this->respond('Status updated.', $this->tickets->setStatus($ticket, $data['status']));
    }

    /** Changes answer with the ticket only; the thread is read separately. */
    private function respond(string $message, CatalogSupportTicket $ticket, int $code = 200): JsonResponse
    {
        return $this->success($message, CatalogSupportTicketResource::make($ticket)->forAdmin()->resolve(), $code);
    }
}
