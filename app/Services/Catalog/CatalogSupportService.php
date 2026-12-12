<?php

namespace App\Services\Catalog;

use App\Models\CatalogSupportTicket;
use App\Repositories\Contracts\CatalogSupportRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Support conversations between a creator and staff. A creator's message opens the ticket; a staff reply answers it. */
class CatalogSupportService
{
    private const PAGE = 50;

    public function __construct(private readonly CatalogSupportRepositoryInterface $tickets) {}

    public function list(array $filters): LengthAwarePaginator
    {
        return $this->tickets->paginate($filters);
    }

    public function find(int $id, ?int $ownerId = null): CatalogSupportTicket
    {
        return $this->tickets->find($id, $ownerId) ?? throw new ModelNotFoundException('Ticket not found.');
    }

    /** @return array{0: CatalogSupportTicket, 1: bool} the ticket with one page of messages, and whether there are earlier ones */
    public function thread(int $id, ?int $ownerId = null, ?int $before = null): array
    {
        $ticket = $this->find($id, $ownerId);

        return [$ticket, $this->tickets->loadMessages($ticket, $before, self::PAGE)];
    }

    public function open(int $ownerId, string $title, string $message): CatalogSupportTicket
    {
        return DB::transaction(function () use ($ownerId, $title, $message) {
            $ticket = $this->tickets->create($ownerId, $title);
            $this->tickets->addMessage($ticket, $ownerId, false, $message, 'open');

            return $ticket;
        });
    }

    /** `$ownerId` limits the reply to that creator's own ticket; null means staff are answering. */
    public function reply(int $id, int $senderId, string $message, ?int $ownerId = null): CatalogSupportTicket
    {
        return DB::transaction(function () use ($id, $senderId, $message, $ownerId) {
            $ticket = $this->tickets->find($id, $ownerId, true) ?? throw new ModelNotFoundException('Ticket not found.');
            $fromStaff = $ownerId === null;
            $this->tickets->addMessage($ticket, $senderId, $fromStaff, $message, $fromStaff ? 'answered' : 'open');

            return $ticket;
        });
    }

    public function setStatus(int $id, string $status): CatalogSupportTicket
    {
        return DB::transaction(function () use ($id, $status) {
            $ticket = $this->tickets->find($id, null, true) ?? throw new ModelNotFoundException('Ticket not found.');
            $this->tickets->setStatus($ticket, $status);

            return $ticket;
        });
    }
}
