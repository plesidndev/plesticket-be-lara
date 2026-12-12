<?php

namespace App\Http\Resources;

use App\Models\CatalogSupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CatalogSupportTicket */
class CatalogSupportTicketResource extends JsonResource
{
    private bool $forAdmin = false;

    private ?bool $hasEarlier = null;

    public function forAdmin(): static
    {
        $this->forAdmin = true;

        return $this;
    }

    /** Include the loaded page of messages. */
    public function withMessages(bool $hasEarlier): static
    {
        $this->hasEarlier = $hasEarlier;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_message_at' => $this->last_message_at->toIso8601String(),
        ];
        if ($this->forAdmin) {
            $data['owner'] = ['id' => $this->owner_id, 'name' => $this->owner?->name, 'email' => $this->owner?->email];
        }
        if ($this->hasEarlier !== null) {
            $data['has_earlier'] = $this->hasEarlier;
            // Staff stay anonymous to the creator: only which side wrote each message is shown.
            $data['messages'] = $this->messages->map(fn ($message) => [
                'id' => $message->id, 'from_staff' => $message->from_staff, 'body' => $message->body, 'created_at' => $message->created_at->toIso8601String(),
            ])->all();
        }

        return $data;
    }
}
