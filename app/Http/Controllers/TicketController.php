<?php

namespace App\Http\Controllers;

use App\Http\Resources\TicketResource;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Support, pour le patient ou la pharmacie. Les tickets d'une pharmacie sont communs à son équipe. */
class TicketController extends Controller
{
    public function __construct(private TicketService $tickets) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return TicketResource::collection($this->requester($request)->tickets()->latest('updated_at')->latest('id')->paginate(20));
    }

    public function show(Request $request, string $ref): TicketResource
    {
        return $this->detail($this->find($request, $ref));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(Ticket::CATEGORIES)],
            'subject' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:4000'],
            'linked_ref' => ['nullable', 'string', 'max:40'],
        ]);
        $ticket = $this->tickets->open($this->requester($request), $data);
        if ($request->user() instanceof PharmacyUser) {
            $request->user()->log('Ticket ouvert', target: $ticket->ref);
        }

        return $this->detail($ticket)->response()->setStatusCode(201);
    }

    public function reply(Request $request, string $ref): TicketResource
    {
        $body = $request->validate(['body' => ['required', 'string', 'max:4000']])['body'];
        $ticket = $this->find($request, $ref);
        $this->tickets->requesterReply($ticket, $body);

        return $this->detail($ticket);
    }

    private function find(Request $request, string $ref): Ticket
    {
        return $this->requester($request)->tickets()->where('ref', $ref)->firstOrFail();
    }

    private function detail(Ticket $ticket): TicketResource
    {
        return new TicketResource($ticket->load(['messages' => fn ($messages) => $messages->orderBy('id')]));
    }

    private function requester(Request $request): Client|Pharmacy
    {
        $account = $request->user();

        return $account instanceof PharmacyUser ? $account->pharmacy : $account;
    }
}
