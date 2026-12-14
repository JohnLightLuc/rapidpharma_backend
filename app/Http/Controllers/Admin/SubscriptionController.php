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
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['nullable', 'in:'.implode(',', array_keys(Plans::all()))],
            'status' => ['nullable', 'in:active,ending,expired,cancelled'],
        ]);
        $notice = today()->addDays(config('rapidpharma.subscription_notice_days'));
        $current = fn ($q) => $q->where('status', 'active')->whereDate('starts_at', '<=', today())->whereDate('ends_at', '>=', today());

        $page = Subscription::with('client', 'payment:id,method')
            ->when($data['plan'] ?? null, fn ($q, $p) => $q->where('plan', $p))
            ->when(($data['status'] ?? null) === 'active', $current)
            ->when(($data['status'] ?? null) === 'ending', fn ($q) => $current($q)->whereDate('ends_at', '<=', $notice))
            ->when(($data['status'] ?? null) === 'expired', fn ($q) => $q->where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($a) => $a->where('status', 'active')->whereDate('ends_at', '<', today()))))
            ->when(($data['status'] ?? null) === 'cancelled', fn ($q) => $q->where('status', 'cancelled'))
            ->latest('id')->paginate(30)->withQueryString();

        $active = $current(Subscription::query())->selectRaw('plan, count(distinct client_id) as n')->groupBy('plan')->pluck('n', 'plan');
        $month = Subscription::where('created_at', '>=', today()->startOfMonth())->selectRaw('count(*) as n, coalesce(sum(price), 0) as total')->first();
        $monthByPlan = Subscription::where('created_at', '>=', today()->startOfMonth())->where('status', '!=', 'cancelled')->groupBy('plan')->selectRaw('plan, sum(price) as total')->pluck('total', 'plan');
        // Renouvellement : abonnements échus le mois dernier suivis d'un autre abonnement du même patient.
        $lastMonth = [today()->subMonthNoOverflow()->startOfMonth(), today()->subMonthNoOverflow()->endOfMonth()];
        $ended = Subscription::whereBetween('ends_at', $lastMonth)->get(['id', 'client_id', 'ends_at']);
        $renewed = $ended->filter(fn (Subscription $s) => Subscription::where('client_id', $s->client_id)->whereKeyNot($s->id)->whereDate('starts_at', '>', $s->ends_at->subDays(10))->exists())->count();
        $labels = config('rapidpharma.plan_services');

        return response()->json([
            'data' => $page->getCollection()->map(fn (Subscription $s) => [
                'client' => ['id' => $s->client->public_id, 'name' => $s->client->anonymized_at ? 'Compte supprimé' : trim($s->client->prenoms.' '.$s->client->nom), 'phone' => $s->client->anonymized_at ? null : $s->client->phone],
                'paid_with' => $s->payment?->method ?? 'wallet',
                'plan' => $s->plan,
                'price' => $s->price,
                'starts_at' => $s->starts_at->toDateString(),
                'ends_at' => $s->ends_at->toDateString(),
                'status' => match (true) {
                    $s->status === 'active' && $s->ends_at->lt(today()) => 'expired',
                    $s->status === 'active' && $s->ends_at->lte($notice) => 'ending',
                    default => $s->status,
                },
                'created_at' => $s->created_at->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => [
                'active' => collect(Plans::all())->map(fn (array $p, string $k) => ['label' => $p['label'], 'price' => $p['price'], 'subscribers' => (int) ($active[$k] ?? 0)])->all(),
                'month' => ['subscriptions' => (int) $month->n, 'amount' => (int) $month->total],
                'renewal' => ['ended' => $ended->count(), 'renewed' => $renewed, 'month' => $lastMonth[0]->toDateString()],
            ],
            'counts' => [
                'all' => Subscription::count(),
                'active' => $current(Subscription::query())->count(),
                'ending' => $current(Subscription::query())->whereDate('ends_at', '<=', $notice)->count(),
                'expired' => Subscription::where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($a) => $a->where('status', 'active')->whereDate('ends_at', '<', today())))->count(),
                'cancelled' => Subscription::where('status', 'cancelled')->count(),
            ],
            'plans' => collect(Plans::all())->map(fn (array $p, string $k) => $p + [
                'key' => $k,
                'service_labels' => array_map(fn ($s) => $labels[$s] ?? $s, $p['services']),
                'subscribers' => (int) ($active[$k] ?? 0),
                'month_revenue' => (int) ($monthByPlan[$k] ?? 0),
            ])->values(),
            'services' => $labels,
        ]);
    }

    /** Nouvelle formule, proposée tout de suite aux patients (sauf si elle est créée suspendue). */
    public function storePlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60', function ($attribute, $value, $fail) {
                if (collect(Plans::all())->contains(fn ($p) => mb_strtolower($p['label']) === mb_strtolower(trim($value)))) {
                    $fail('Une formule porte déjà ce nom.');
                }
            }],
            'price' => ['required', 'integer', 'min:0', 'max:1000000'],
            'months' => ['required', 'integer', 'between:1,24'],
            'description' => ['nullable', 'string', 'max:300'],
            'services' => ['required', 'array', 'min:1'],
            'services.*' => ['string', 'in:'.implode(',', array_keys(config('rapidpharma.plan_services')))],
            'active' => ['sometimes', 'boolean'],
        ]);
        $key = Plans::create(['label' => trim($data['label']), 'services' => array_values(array_unique($data['services']))] + $data);
        $request->user()->audit('Formule créée', $data['label'], ['price' => $data['price'], 'months' => $data['months']]);

        return response()->json(['data' => Plans::all()[$key] + ['key' => $key]], 201);
    }

    /** Modifier une formule : prix, durée, description, services, ou la suspendre. Les abonnés en cours gardent leurs conditions. */
    public function plan(Request $request, string $plan): JsonResponse
    {
        abort_unless(array_key_exists($plan, Plans::all()), 404);
        $data = $request->validate([
            'price' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'months' => ['sometimes', 'integer', 'between:1,24'],
            'description' => ['sometimes', 'string', 'max:300'],
            'services' => ['sometimes', 'array', 'min:1'],
            'services.*' => ['string', 'in:'.implode(',', array_keys(config('rapidpharma.plan_services')))],
            'active' => ['sometimes', 'boolean'],
        ]);
        $before = Plans::all()[$plan];
        Plans::put($plan, $data + (isset($data['services']) ? ['services' => array_values(array_unique($data['services']))] : []));
        $after = Plans::all()[$plan];
        $action = match (true) {
            isset($data['active']) && ! $data['active'] && $before['active'] => 'Formule suspendue',
            isset($data['active']) && $data['active'] && ! $before['active'] => 'Formule réactivée',
            default => 'Formule modifiée',
        };
        $request->user()->audit($action, $before['label'], ['before' => array_diff_key(array_udiff_assoc($before, $after, fn ($a, $b) => $a == $b ? 0 : 1), ['label' => 1]), 'after' => array_diff_key(array_udiff_assoc($after, $before, fn ($a, $b) => $a == $b ? 0 : 1), ['label' => 1])]);

        return response()->json(['data' => $after + ['key' => $plan]]);
    }
}
