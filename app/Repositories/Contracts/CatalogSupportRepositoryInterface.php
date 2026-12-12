<?php

namespace App\Repositories\Contracts;

use App\Models\CatalogSupportTicket;
use Illuminate\Pagination\LengthAwarePaginator;

interface CatalogSupportRepositoryInterface
{
    /** @param array{owner_id?: ?int, status?: ?string, q?: ?string, limit?: ?int} $filters */
    public function paginate(array $filters): LengthAwarePaginator;

    public function find(int $id, ?int $ownerId = null, bool $lock = false): ?CatalogSupportTicket;

    public function create(int $ownerId, string $title): CatalogSupportTicket;

    /** Load the newest `$limit` messages (older than `$before`), oldest first, and whether earlier ones exist. */
    public function loadMessages(CatalogSupportTicket $ticket, ?int $before, int $limit): bool;

    public function addMessage(CatalogSupportTicket $ticket, int $senderId, bool $fromStaff, string $body, string $status): void;

    public function setStatus(CatalogSupportTicket $ticket, string $status): void;
}
