<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Search;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Notifications\NotificationType;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Patients vus par le support (module `clients`). Les données de santé n'y figurent pas. */
class ClientController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,suspended,deleted'],
            'plan' => ['nullable', 'in:subscribed,free'],
        ]);
        $subscribed = fn ($q) => $q->where('status', 'active')->whereDate('starts_at', '<=', now())->whereDate('ends_at', '>=', now());
        $like = isset($data['q']) ? '%'.addcslashes(str_replace(' ', '', $data['q']), '%_\\').'%' : null;
        $text = isset($data['q']) ? '%'.addcslashes($data['q'], '%_\\').'%' : null;

        $page = Client::withCount('searches')->with(['subscriptions' => $subscribed])
            ->when(($data['plan'] ?? null) === 'subscribed', fn ($q) => $q->whereHas('subscriptions', $subscribed))
            ->when(($data['plan'] ?? null) === 'free', fn ($q) => $q->whereDoesntHave('subscriptions', $subscribed))
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->whereAny(['public_id', 'phone'], 'like', $like)->orWhereAny(['nom', 'prenoms', 'email'], 'like', $text)))
            ->when(($data['status'] ?? null) === 'deleted', fn ($q) => $q->whereNotNull('anonymized_at'))
            ->when(in_array($data['status'] ?? null, ['active', 'suspended'], true), fn ($q) => $q->whereNull('anonymized_at')->where('status', $data['status']))
            ->latest('id')->paginate(25)->withQueryString();

        $existing = Client::whereNull('anonymized_at');
        $total = (clone $existing)->count();
        $subscribers = (clone $existing)->whereHas('subscriptions', $subscribed)->count();
        $searchers = Search::where('created_at', '>=', now()->subDays(30))->distinct()->count('client_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (Client $c) => $this->card($c) + ['searches' => $c->searches_count, 'plan' => $c->subscriptions->sortByDesc('ends_at')->first()?->plan]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => [
                'all' => $total,
                'subscribed' => $subscribers,
                'free' => $total - $subscribers,
                'suspended' => (clone $existing)->where('status', 'suspended')->count(),
            ],
            'summary' => [
                'new_week' => (clone $existing)->where('created_at', '>=', now()->subDays(7))->count(),
                'wallets' => (int) (clone $existing)->sum('wallet'),
                // Recherches des 30 derniers jours par patient ayant cherché au moins une fois.
                'searches_per_user' => $searchers ? round(Search::where('created_at', '>=', now()->subDays(30))->count() / $searchers, 1) : null,
            ],
        ]);
    }

    public function show(Client $client): JsonResponse
    {
        $client->load('organismes');
        $subscription = $client->activeSubscription();

        return response()->json(['data' => $this->card($client) + [
            'email' => $client->anonymized_at ? null : $client->email,
            'birth_date' => $client->anonymized_at ? null : $client->birth_date?->toDateString(),
            'last_login_at' => $client->last_login_at?->toIso8601String(),
            'organismes' => $client->organismes->pluck('name')->values(),
            'subscription' => $subscription ? [
                'id' => $subscription->id, 'plan' => $subscription->plan, 'price' => $subscription->price,
                'starts_at' => $subscription->starts_at->toDateString(), 'ends_at' => $subscription->ends_at->toDateString(),
                'paid_with' => $subscription->payment?->method ?? 'wallet',
            ] : null,
            'searches_count' => $client->searches()->count(),
            'transactions' => $client->walletTransactions()->with('admin:id,name')->latest('id')->limit(15)->get()->map($this->transaction(...)),
            'searches' => $client->searches()->with('code:id,code')->latest('id')->limit(10)->get()->map(fn (Search $s) => [
                'ref' => $s->ref, 'mode' => $s->mode, 'status' => $s->status, 'cost' => $s->cost, 'created_at' => $s->created_at->toIso8601String(),
                'products' => count($s->products ?? []), 'code' => $s->code?->code,
            ]),
            'tickets' => $client->tickets()->latest('id')->limit(5)->get()->map(fn (Ticket $t) => [
                'ref' => $t->ref, 'subject' => $t->subject, 'status' => $t->status, 'created_at' => $t->created_at->toIso8601String(),
            ]),
        ]]);
    }

    /** Historique complet du porte-monnaie, paginé par 30. */
    public function transactions(Client $client): JsonResponse
    {
        $page = $client->walletTransactions()->with('admin:id,name')->latest('id')->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map($this->transaction(...)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Suspendre ferme toutes les connexions du patient ; il ne peut plus se reconnecter. */
    public function status(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended'],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'max:500'],
        ], ['reason.required_if' => 'Indiquez le motif de la suspension.']);
        $this->ensureExisting($client);
        if ($client->status === $data['status']) {
            throw new ApiException(409, 'same_status', 'Le compte a déjà ce statut.');
        }

        DB::transaction(function () use ($request, $client, $data) {
            $client->update(['status' => $data['status']]);
            if ($data['status'] === 'suspended') {
                $client->tokens()->delete();
            }
            $request->user()->audit($data['status'] === 'suspended' ? 'Patient suspendu' : 'Patient réactivé', $client->public_id, array_filter(['reason' => $data['reason'] ?? null]));
        });

        return $this->show($client->refresh());
    }

    /** Geste commercial sur le porte-monnaie. Un recrédit de recherche passe par la recherche ou le ticket. */
    public function credit(Request $request, Client $client, WalletService $wallet): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:100', 'max:10000'],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        $this->ensureExisting($client);

        DB::transaction(function () use ($request, $client, $wallet, $data) {
            $wallet->credit($client, $data['amount'], 'recredit', $data['reason'], $request->user());
            $request->user()->audit('Crédit porte-monnaie', $client->public_id, $data);
        });
        $client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', "{$data['amount']} FCFA ont été ajoutés à votre porte-monnaie par RapidPharma.", ['amount' => $data['amount']]);

        return $this->show($client->refresh());
    }

    /** Prolonger l'abonnement en cours (geste commercial) ou le résilier : il prend fin aujourd'hui, sans remboursement. */
    public function subscription(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:extend,cancel'],
            'days' => ['required_if:action,extend', 'integer', 'between:1,90'],
            'reason' => ['required', 'string', 'max:200'],
        ], ['reason.required' => 'Indiquez le motif.']);
        $this->ensureExisting($client);
        $subscription = $client->activeSubscription() ?? throw new ApiException(409, 'no_subscription', "Ce patient n'a pas d'abonnement en cours.");

        if ($data['action'] === 'extend') {
            $subscription->update(['ends_at' => $subscription->ends_at->addDays($data['days'])]);
            $request->user()->audit('Abonnement prolongé', $client->public_id, ['days' => $data['days'], 'reason' => $data['reason']]);
            $client->inform(NotificationType::SubscriptionChanged, 'Abonnement prolongé', "Votre abonnement est prolongé de {$data['days']} jours, jusqu'au {$subscription->ends_at->locale('fr')->isoFormat('D MMMM YYYY')}.");
        } else {
            $subscription->update(['status' => 'cancelled', 'ends_at' => today()]);
            $request->user()->audit('Abonnement résilié', $client->public_id, ['reason' => $data['reason']]);
            $client->inform(NotificationType::SubscriptionChanged, 'Abonnement résilié', "Votre abonnement a été résilié par RapidPharma. Motif : {$data['reason']}");
        }

        return $this->show($client->refresh());
    }

    private function card(Client $c): array
    {
        $deleted = $c->anonymized_at !== null;

        return [
            'id' => $c->public_id,
            'name' => $deleted ? 'Compte supprimé' : trim($c->prenoms.' '.$c->nom),
            'phone' => $deleted ? null : $c->phone,
            'status' => $deleted ? 'deleted' : $c->status,
            'wallet' => $c->wallet,
            'created_at' => $c->created_at->toIso8601String(),
        ];
    }

    private function transaction(WalletTransaction $t): array
    {
        return ['type' => $t->type, 'label' => $t->label(), 'amount' => $t->amount, 'reference' => $t->reference, 'admin' => $t->admin?->name, 'created_at' => $t->created_at->toIso8601String()];
    }

    private function ensureExisting(Client $client): void
    {
        if ($client->anonymized_at) {
            throw new ApiException(409, 'account_deleted', 'Ce compte a été supprimé par le patient.');
        }
    }
}
