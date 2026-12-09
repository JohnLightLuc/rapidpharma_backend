<?php

namespace App\Http\Resources;

use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ticket vu par l'équipe, avec le fil complet dans le détail.
 *
 * @mixin Ticket
 */
class AdminTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $requester = $this->requester;

        return [
            ...$this->only('ref', 'origin', 'subject', 'category', 'priority', 'status', 'linked_ref', 'close_reason'),
            'requester' => $requester instanceof Client
                ? ['id' => $requester->public_id, 'name' => trim("{$requester->prenoms} {$requester->nom}"), 'phone' => $requester->anonymized_at ? null : $requester->phone]
                : ['id' => $requester?->code, 'name' => $requester?->name, 'phone' => $requester?->phone],
            'assignee' => $this->assignee?->only('id', 'name'),
            'messages' => $this->whenLoaded('messages', fn () => $this->messages->map(fn (TicketMessage $message) => [
                ...$message->only('id', 'kind', 'body'),
                'admin' => $message->admin?->name,
                'sent_at' => $message->created_at->toIso8601String(),
            ])),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
            'first_response_at' => $this->first_response_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
        ];
    }
}
