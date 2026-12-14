<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminTicketResource;
use App\Models\Admin;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    public function __construct(private TicketService $tickets) {}

    /** Sans `status`, tous les tickets non clôturés ; les derniers modifiés d'abord. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(Ticket::STATUSES))],
            'origin' => ['nullable', 'in:client,pharmacy'],
            'mine' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tickets = Ticket::with(['assignee', 'requester'])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status), fn ($query) => $query->where('status', '!=', 'closed'))
            ->when($data['origin'] ?? null, fn ($query, $origin) => $query->where('origin', $origin))
            ->when($request->boolean('mine'), fn ($query) => $query->where('assigned_to', $request->user()->id))
            ->when($data['q'] ?? null, fn ($query, $q) => $query->whereAny(['ref', 'subject', 'linked_ref'], 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->latest('updated_at')->latest('id')->paginate(30)->withQueryString();

        $byStatus = Ticket::query()->when($data['origin'] ?? null, fn ($query, $origin) => $query->where('origin', $origin))
            ->when($request->boolean('mine'), fn ($query) => $query->where('assigned_to', $request->user()->id))
            ->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $answered = Ticket::whereNotNull('first_response_at')->where('created_at', '>=', now()->subDays(30))->get(['created_at', 'first_response_at']);

        return AdminTicketResource::collection($tickets)->additional([
            'counts' => [
                'new' => Ticket::where('status', 'new')->count(),
                'in_progress' => Ticket::whereIn('status', ['in_progress', 'waiting'])->count(),
                'unassigned' => Ticket::whereNull('assigned_to')->where('status', '!=', 'closed')->count(),
                'waiting' => Ticket::where('status', 'waiting')->count(),
            ],
            // Par état, avec les filtres d'origine et « à moi ».
            'by_status' => collect(Ticket::STATUSES)->map(fn ($l, $k) => (int) ($byStatus[$k] ?? 0))->all() + ['active' => (int) $byStatus->except('closed')->sum()],
            'first_response_minutes' => $answered->isEmpty() ? null : (int) round($answered->avg(fn (Ticket $t) => $t->created_at->diffInMinutes($t->first_response_at))),
        ]);
    }

    /** Listes des formulaires, avec les administrateurs à qui un ticket peut être assigné. */
    public function options(): JsonResponse
    {
        return response()->json(['data' => [
            'statuses' => Ticket::STATUSES,
            'categories' => Ticket::CATEGORIES,
            'priorities' => Ticket::PRIORITIES,
            'close_reasons' => Ticket::CLOSE_REASONS,
            'assignees' => Admin::where('status', 'active')->orderBy('name')->get()->filter(fn (Admin $admin) => $admin->canWrite('tickets'))->map->only('id', 'name')->values(),
        ]]);
    }

    public function show(Ticket $ticket): AdminTicketResource
    {
        return new AdminTicketResource($ticket->load(['assignee', 'requester', 'messages' => fn ($messages) => $messages->with('admin')->orderBy('id')]));
    }

    public function update(Request $request, Ticket $ticket): AdminTicketResource
    {
        $data = $request->validate([
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:admins,id'],
            'status' => ['sometimes', 'required', 'in:new,in_progress,waiting,solved'],
            'priority' => ['sometimes', 'required', Rule::in(Ticket::PRIORITIES)],
        ]);
        $by = $request->user();
        DB::transaction(function () use ($data, $ticket, $by) {
            if (array_key_exists('assigned_to', $data)) {
                $this->tickets->assign($ticket, $data['assigned_to'] ? Admin::findOrFail($data['assigned_to']) : null, $by);
            }
            if (isset($data['status'])) {
                $this->tickets->setStatus($ticket, $data['status'], $by);
            }
            if (isset($data['priority'])) {
                $this->tickets->setPriority($ticket, $data['priority'], $by);
            }
        });

        return $this->show($ticket);
    }

    public function take(Request $request, Ticket $ticket): AdminTicketResource
    {
        $this->tickets->assign($ticket, $request->user(), $request->user());

        return $this->show($ticket);
    }

    public function reply(Request $request, Ticket $ticket): AdminTicketResource
    {
        // `internal` est obligatoire : une note ne doit jamais partir au demandeur par oubli.
        $data = $request->validate(['body' => ['required', 'string', 'max:4000'], 'internal' => ['required', 'boolean']]);
        $this->tickets->reply($ticket, $request->user(), $data['body'], $request->boolean('internal'));

        return $this->show($ticket);
    }

    public function recredit(Request $request, Ticket $ticket): AdminTicketResource
    {
        $this->tickets->recredit($ticket, $request->user());

        return $this->show($ticket);
    }

    public function close(Request $request, Ticket $ticket): AdminTicketResource
    {
        $data = $request->validate(['reason' => ['required', Rule::in(Ticket::CLOSE_REASONS)], 'message' => ['nullable', 'string', 'max:2000']]);
        $this->tickets->close($ticket, $request->user(), $data['reason'], $data['message'] ?? null);

        return $this->show($ticket);
    }

    public function reopen(Request $request, Ticket $ticket): AdminTicketResource
    {
        $this->tickets->reopen($ticket, $request->user());

        return $this->show($ticket);
    }
}
