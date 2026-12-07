<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A manual bank transfer as the review queue sees it: what the buyer owes,
 * what they claim to have sent, and the account it should have landed in.
 */
class AdminTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $order = $this->order;

        return [
            'id'               => $this->id,
            'reference_id'     => $this->reference_id,
            'status'           => $this->status->value,
            'status_label'     => $this->status->label(),
            'amount'           => (float) $this->amount,
            'requires_refund'  => (bool) $this->requires_refund,

            'destination'      => [
                'bank_name'      => $this->provider_payload['bank_name'] ?? null,
                'account_number' => $this->account_number,
                'account_holder' => $this->provider_payload['account_holder'] ?? null,
            ],

            'sender_name'      => $this->sender_name,
            'sender_bank'      => $this->sender_bank,
            'proof_uploaded_at' => $this->proof_uploaded_at?->toISOString(),
            'proof_url'        => $this->hasProof() ? url("/api/admin/transfers/{$this->id}/proof") : null,
            // Lets the console pick an <img> or a PDF viewer without fetching the file first.
            'proof_type'       => $this->hasProof()
                ? (strtolower(pathinfo($this->proof_path, PATHINFO_EXTENSION)) === 'pdf' ? 'pdf' : 'image')
                : null,

            'verified_at'      => $this->verified_at?->toISOString(),
            'verified_by'      => $this->verifier ? ['uid' => $this->verifier->uid, 'name' => $this->verifier->name] : null,
            'rejection_reason' => $this->rejection_reason,
            'paid_at'          => $this->paid_at?->toISOString(),
            'created_at'       => $this->created_at->toISOString(),

            'order'            => $order ? [
                'order_number' => $order->order_number,
                'status'       => $order->status->value,
                'total_price'  => (float) $order->total_price,
                'buyer'        => [
                    'uid'   => $order->buyer?->uid,
                    'name'  => $order->buyer?->name ?? $order->buyer_name,
                    'email' => $order->buyer?->email,
                    'phone' => $order->buyer?->phone ?? $order->buyer_phone,
                ],
                'event'        => $order->event ? [
                    'id'    => $order->event->id,
                    'title' => $order->event->title,
                ] : null,
            ] : null,
        ];
    }
}
