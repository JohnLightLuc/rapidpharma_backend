<?php

namespace App\Http\Resources;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ticket vu par le demandeur : ni notes internes, ni événements, ni nom d'administrateur.
 *
 * @mixin Ticket
 */
class TicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only('ref', 'subject', 'category', 'status', 'linked_ref', 'close_reason'),
            'messages' => $this->whenLoaded('messages', fn () => $this->messages->whereIn('kind', ['requester', 'admin'])->values()->map(fn (TicketMessage $message) => [
                'id' => $message->id,
                'from' => $message->kind === 'admin' ? 'support' : 'me',
                'body' => $message->body,
                'sent_at' => $message->created_at->toIso8601String(),
            ])),
            'created_at' => $this->created_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
        ];
    }
}
