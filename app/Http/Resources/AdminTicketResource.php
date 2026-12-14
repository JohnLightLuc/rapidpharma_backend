<?php

namespace App\Http\Resources;

use App\Models\Client;
use App\Models\Search;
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
    private function recreditAmount(): ?int
    {
        if ($this->category !== 'recredit' || $this->origin !== 'client' || ! $this->linked_ref) {
            return null;
        }
        $search = Search::where('ref', $this->linked_ref)->where('client_id', $this->requester_id)->first(['cost', 'status']);

        return $search && $search->cost > 0 && $search->status !== 'recredited' ? (int) $search->cost : null;
    }

    public function toArray(Request $request): array
    {
        $requester = $this->requester;

        return [
            ...$this->only('ref', 'origin', 'subject', 'category', 'priority', 'status', 'linked_ref', 'close_reason'),
            'requester' => $requester instanceof Client
                ? ['id' => $requester->public_id, 'name' => trim("{$requester->prenoms} {$requester->nom}"), 'phone' => $requester->anonymized_at ? null : $requester->phone]
                : ['id' => $requester?->code, 'name' => $requester?->name, 'phone' => $requester?->phone],
            'assignee' => $this->assignee?->only('id', 'name'),
            // Montant qu'un recrédit rendrait au patient, si la recherche liée a été payée et pas encore recréditée.
            'recredit_amount' => $this->when($this->relationLoaded('messages'), fn () => $this->recreditAmount()),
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
