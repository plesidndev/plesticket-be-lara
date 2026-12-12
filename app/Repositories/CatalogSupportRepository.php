<?php

namespace App\Repositories;

use App\Models\CatalogSupportTicket;
use App\Repositories\Contracts\CatalogSupportRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class CatalogSupportRepository implements CatalogSupportRepositoryInterface
{
    public function paginate(array $filters): LengthAwarePaginator
    {
        return CatalogSupportTicket::query()->with('owner:id,name,email')
            ->when($filters['owner_id'] ?? null, fn ($query, $owner) => $query->where('owner_id', $owner))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, function ($query, $term) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
                $query->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderByDesc('last_message_at')->orderByDesc('id')->paginate($filters['limit'] ?? 20);
    }

    public function find(int $id, ?int $ownerId = null, bool $lock = false): ?CatalogSupportTicket
    {
        return CatalogSupportTicket::whereKey($id)->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function create(int $ownerId, string $title): CatalogSupportTicket
    {
        return CatalogSupportTicket::create(['owner_id' => $ownerId, 'title' => $title, 'status' => 'open', 'last_message_at' => now()]);
    }

    public function loadMessages(CatalogSupportTicket $ticket, ?int $before, int $limit): bool
    {
        $messages = $ticket->messages()->reorder()->orderByDesc('id')->when($before !== null, fn ($query) => $query->where('id', '<', $before))->limit($limit + 1)->get();
        $ticket->setRelation('messages', $messages->take($limit)->reverse()->values());

        return $messages->count() > $limit;
    }

    public function addMessage(CatalogSupportTicket $ticket, int $senderId, bool $fromStaff, string $body, string $status): void
    {
        $ticket->messages()->create(['sender_id' => $senderId, 'from_staff' => $fromStaff, 'body' => $body]);
        $ticket->update(['status' => $status, 'last_message_at' => now()]);
    }

    public function setStatus(CatalogSupportTicket $ticket, string $status): void
    {
        $ticket->update(['status' => $status]);
    }
}
