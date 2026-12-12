<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogSupportTicketResource;
use App\Models\CatalogSupportTicket;
use App\Services\Catalog\CatalogSupportService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in creator's own support tickets. Every lookup is scoped to them. */
class CatalogSupportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly CatalogSupportService $tickets) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $this->tickets->list(['owner_id' => auth('api')->id(), 'limit' => (int) ($data['limit'] ?? 20)]);

        return $this->paginated('Tickets retrieved.', CatalogSupportTicketResource::collection($page->items())->resolve(), $page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:150'], 'message' => ['required', 'string', 'max:5000']]);

        return $this->respond('Ticket created.', $this->tickets->open(auth('api')->id(), $data['title'], $data['message']), 201);
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'integer', 'min:1']]);
        [$found, $hasEarlier] = $this->tickets->thread($ticket, auth('api')->id(), isset($data['before']) ? (int) $data['before'] : null);
        $resource = CatalogSupportTicketResource::make($found)->withMessages($hasEarlier);

        return $this->success('Ticket retrieved.', $resource->resolve());
    }

    public function reply(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'max:5000']]);

        return $this->respond('Reply sent.', $this->tickets->reply($ticket, auth('api')->id(), $data['message'], auth('api')->id()), 201);
    }

    /** Changes answer with the ticket only; the thread is read separately. */
    private function respond(string $message, CatalogSupportTicket $ticket, int $code = 200): JsonResponse
    {
        return $this->success($message, CatalogSupportTicketResource::make($ticket)->resolve(), $code);
    }
}
