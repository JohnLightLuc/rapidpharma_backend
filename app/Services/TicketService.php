<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Search;
use App\Models\SearchDispatch;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Tickets de support (RG-90 à RG-95). Chaque action de l'équipe laisse un événement dans le fil. */
class TicketService
{
    public function __construct(private WalletService $wallet, private SearchService $searches) {}

    /** @param  array{category: string, subject: string, body: string, linked_ref?: ?string}  $data */
    public function open(Client|Pharmacy $requester, array $data): Ticket
    {
        $linked = $data['linked_ref'] ?? null;
        if ($linked && ! $this->owns($requester, $linked)) {
            throw new ApiException(422, 'linked_ref_unknown', "L'élément lié est introuvable.");
        }
        if ($data['category'] === 'recredit' && ! ($requester instanceof Client && $linked && $requester->searches()->where('ref', $linked)->exists())) {
            throw new ApiException(422, 'search_required', 'Indiquez la recherche à recréditer.');
        }

        return DB::transaction(function () use ($requester, $data, $linked) {
            $ticket = $requester->tickets()->create(['ref' => $this->ref(), 'subject' => $data['subject'], 'category' => $data['category'], 'linked_ref' => $linked])->refresh();
            $ticket->messages()->create(['kind' => 'requester', 'body' => $data['body']]);

            return $ticket;
        });
    }

    /** Message du demandeur : le ticket revient à l'équipe, même s'il était résolu. */
    public function requesterReply(Ticket $ticket, string $body): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($body) {
            $ticket->messages()->create(['kind' => 'requester', 'body' => $body]);
            if ($ticket->status !== 'new') {
                $ticket->status = 'in_progress';
            }
        });
    }

    public function assign(Ticket $ticket, ?Admin $to, Admin $by): void
    {
        if ($to && ($to->status !== 'active' || ! $to->canWrite('tickets'))) {
            throw new ApiException(422, 'not_assignable', "Cet administrateur n'est pas actif ou ne traite pas les tickets.");
        }
        $this->change($ticket, function (Ticket $ticket) use ($to, $by) {
            if ($ticket->assigned_to === $to?->id) {
                return;
            }
            $ticket->assigned_to = $to?->id;
            if ($to && $ticket->status === 'new') {
                $ticket->status = 'in_progress';
            }
            $this->event($ticket, $by, $to ? "Assigné à {$to->name}" : 'Assignation retirée');
            $by->audit('Ticket assigné', $ticket->ref, ['to' => $to?->name]);
        });
    }

    public function setStatus(Ticket $ticket, string $status, Admin $by): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($status, $by) {
            if ($ticket->status !== $status) {
                $ticket->status = $status;
                $this->event($ticket, $by, 'Statut : '.Ticket::STATUSES[$status]);
            }
        });
    }

    public function setPriority(Ticket $ticket, string $priority, Admin $by): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($priority, $by) {
            if ($ticket->priority !== $priority) {
                $ticket->priority = $priority;
                $this->event($ticket, $by, "Priorité : {$priority}");
            }
        });
    }

    /** Réponse publique, ou note interne que le demandeur ne voit jamais (RG-93). Répondre prend le ticket en charge. */
    public function reply(Ticket $ticket, Admin $by, string $body, bool $internal): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($by, $body, $internal) {
            $ticket->messages()->create(['kind' => $internal ? 'note' : 'admin', 'admin_id' => $by->id, 'body' => $body]);
            $ticket->assigned_to ??= $by->id;
            if ($internal) {
                $ticket->status = $ticket->status === 'new' ? 'in_progress' : $ticket->status;

                return;
            }
            $ticket->status = 'waiting';
            $ticket->first_response_at ??= now();
            $this->inform($ticket, 'ticket.reply', 'Le support vous a répondu', $ticket->subject);
        });
    }

    /**
     * Recherche payée dont toutes les réponses sont négatives : le recrédit est décidé par le support.
     * Sans aucune réponse, il est déjà automatique (SearchService::close).
     */
    public function recredit(Ticket $ticket, Admin $by): void
    {
        if ($ticket->category !== 'recredit' || $ticket->origin !== 'client') {
            throw new ApiException(422, 'not_a_recredit', "Ce ticket n'est pas une demande de recrédit.");
        }
        $search = Search::with(['client', 'code'])->where('ref', $ticket->linked_ref)->where('client_id', $ticket->requester_id)->firstOrFail();
        $this->searches->close($search);

        $this->change($ticket, function (Ticket $ticket) use ($search, $by) {
            $this->searches->lock($search);
            $refusal = match (true) {
                $search->status === 'recredited' => 'Cette recherche a déjà été recréditée.',
                $search->cost === 0 => "Cette recherche n'a rien coûté au patient.",
                ! $search->ended_at => 'Cette recherche est encore en cours.',
                $search->status !== 'answered' || $search->responses()->where('kind', '!=', 'none')->exists() => 'Une pharmacie a proposé des produits, ou le patient a arrêté la recherche : recrédit impossible.',
                default => null,
            };
            if ($refusal) {
                throw new ApiException(409, 'recredit_refused', $refusal, ['search_status' => $search->status]);
            }
            $this->wallet->credit($search->client, $search->cost, 'recredit', $search->ref, $by);
            $search->update(['status' => 'recredited']);
            $this->event($ticket, $by, "{$search->cost} F recrédités sur le porte-monnaie");
            $by->audit('Recrédit recherche', $search->ref, ['amount' => $search->cost, 'ticket' => $ticket->ref]);
            $this->inform($ticket, 'ticket.recredit', 'Recherche recréditée', "{$search->cost} FCFA ont été recrédités sur votre porte-monnaie.");
        });
    }

    public function close(Ticket $ticket, Admin $by, string $reason, ?string $message): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($by, $reason, $message) {
            if ($message) {
                $ticket->messages()->create(['kind' => 'admin', 'admin_id' => $by->id, 'body' => $message]);
                $ticket->first_response_at ??= now();
            }
            $ticket->fill(['status' => 'closed', 'close_reason' => $reason, 'closed_at' => now()]);
            $this->event($ticket, $by, "Ticket clôturé · {$reason}");
            $by->audit('Ticket clôturé', $ticket->ref, ['reason' => $reason]);
            $this->inform($ticket, 'ticket.closed', 'Votre demande est clôturée', $ticket->subject);
        });
    }

    public function reopen(Ticket $ticket, Admin $by): void
    {
        $this->change($ticket, function (Ticket $ticket) use ($by) {
            $ticket->fill(['status' => 'in_progress', 'close_reason' => null, 'closed_at' => null]);
            $this->event($ticket, $by, 'Ticket rouvert');
            $by->audit('Ticket rouvert', $ticket->ref);
        }, closed: true);
    }

    /** Relit le ticket en le verrouillant : deux administrateurs peuvent agir en même temps. */
    private function change(Ticket $ticket, callable $write, bool $closed = false): void
    {
        DB::transaction(function () use ($ticket, $write, $closed) {
            $ticket->setRawAttributes(Ticket::lockForUpdate()->findOrFail($ticket->id)->getAttributes(), true);
            if (($ticket->status === 'closed') !== $closed) {
                throw $closed
                    ? new ApiException(409, 'ticket_open', "Ce ticket n'est pas clôturé.")
                    : new ApiException(409, 'ticket_closed', 'Ce ticket est clôturé.');
            }
            $write($ticket);
            $ticket->updated_at = now(); // remonte dans la liste, même pour un simple message
            $ticket->save();
        });
    }

    private function event(Ticket $ticket, Admin $by, string $text): void
    {
        $ticket->messages()->create(['kind' => 'system', 'admin_id' => $by->id, 'body' => $text]);
    }

    /** Le patient, ou tous les membres actifs de la pharmacie. */
    private function inform(Ticket $ticket, string $type, string $title, string $body): void
    {
        $accounts = $ticket->origin === 'client' ? Client::whereKey($ticket->requester_id)->get() : PharmacyUser::where('pharmacy_id', $ticket->requester_id)->where('active', true)->get();
        $accounts->each(fn (Client|PharmacyUser $account) => $account->inform($type, $title, $body, ['ticket' => $ticket->ref]));
    }

    /** Recherche, paiement ou box que le demandeur peut citer. */
    private function owns(Client|Pharmacy $requester, string $ref): bool
    {
        return $requester instanceof Client
            ? $requester->searches()->where('ref', $ref)->exists() || $requester->payments()->where('ref', $ref)->exists() || CollectionBox::where('code', $ref)->exists()
            : $requester->box()->where('code', $ref)->exists() || SearchDispatch::where('pharmacy_id', $requester->id)->whereHas('search', fn ($search) => $search->where('ref', $ref))->exists();
    }

    private function ref(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $ref = 'TK-'.now()->format('ym').'-'.random_int(10000, 99999);
            if (! Ticket::where('ref', $ref)->exists()) {
                return $ref;
            }
        }

        throw new RuntimeException('Aucune référence de ticket libre.');
    }
}
