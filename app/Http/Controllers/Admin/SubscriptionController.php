<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Support\Plans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Abonnements des patients (module `subs`). Lecture seule : le patient souscrit depuis l'application. */
class SubscriptionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['nullable', 'in:'.implode(',', array_keys(config('rapidpharma.plans')))],
            'status' => ['nullable', 'in:active,ending,expired,cancelled'],
        ]);
        $notice = today()->addDays(config('rapidpharma.subscription_notice_days'));
        $current = fn ($q) => $q->where('status', 'active')->whereDate('starts_at', '<=', today())->whereDate('ends_at', '>=', today());

        $page = Subscription::with('client')
            ->when($data['plan'] ?? null, fn ($q, $p) => $q->where('plan', $p))
            ->when(($data['status'] ?? null) === 'active', $current)
            ->when(($data['status'] ?? null) === 'ending', fn ($q) => $current($q)->whereDate('ends_at', '<=', $notice))
            ->when(($data['status'] ?? null) === 'expired', fn ($q) => $q->where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($a) => $a->where('status', 'active')->whereDate('ends_at', '<', today()))))
            ->when(($data['status'] ?? null) === 'cancelled', fn ($q) => $q->where('status', 'cancelled'))
            ->latest('id')->paginate(30)->withQueryString();

        $active = $current(Subscription::query())->selectRaw('plan, count(distinct client_id) as n')->groupBy('plan')->pluck('n', 'plan');
        $month = Subscription::where('created_at', '>=', today()->startOfMonth())->selectRaw('count(*) as n, coalesce(sum(price), 0) as total')->first();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Subscription $s) => [
                'client' => ['id' => $s->client->public_id, 'name' => $s->client->anonymized_at ? 'Compte supprimé' : trim($s->client->prenoms.' '.$s->client->nom)],
                'plan' => $s->plan,
                'price' => $s->price,
                'starts_at' => $s->starts_at->toDateString(),
                'ends_at' => $s->ends_at->toDateString(),
                'status' => $s->status === 'active' && $s->ends_at->lt(today()) ? 'expired' : $s->status,
                'created_at' => $s->created_at->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => [
                'active' => collect(Plans::all())->map(fn (array $p, string $k) => ['label' => $p['label'], 'price' => $p['price'], 'subscribers' => (int) ($active[$k] ?? 0)])->all(),
                'month' => ['subscriptions' => (int) $month->n, 'amount' => (int) $month->total],
            ],
        ]);
    }
}
