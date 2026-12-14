<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Reservation;
use App\Models\WalletTransaction;
use App\Services\PayoutService;
use App\Support\Plans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Trésorerie d'un mois (module `treso`), en FCFA.
 * Une part de frais est acquise quand la réservation est retirée, ou confirmée puis non retirée ; refusée, elle est recréditée.
 */
class TreasuryController extends Controller
{
    private const METHODS = ['wave', 'orange_money', 'mtn_momo', 'moov_money', 'wallet'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'period' => ['nullable', 'in:month,quarter,all'],
        ], ['month.date_format' => 'Entrez un mois au format AAAA-MM.']);
        $month = $data['month'] ?? now()->format('Y-m');
        $period = $data['period'] ?? 'month';
        [$from, $to] = $this->range($month, $period);
        $figures = $this->figures($from, $to);
        // Période précédente de même durée, pour l'évolution du revenu net.
        $previous = $period === 'all' ? null : $this->figures($from->copy()->subMonthsNoOverflow($period === 'quarter' ? 3 : 1), $from)['net'];

        $monthly = [];
        $last = Carbon::createFromFormat('!Y-m', $month);
        for ($i = 5; $i >= 0; $i--) {
            $m = $last->copy()->subMonthsNoOverflow($i);
            $r = $this->revenue($m, $m->copy()->addMonth());
            $monthly[] = ['month' => $m->format('Y-m'), 'subscriptions' => $r['subscriptions'], 'searches' => $r['searches'] + $r['reservation_fees']];
        }

        return response()->json(['data' => [
            'month' => $month,
            'period' => $period,
            'from' => $from->toDateString(),
            'to' => $to->copy()->subDay()->toDateString(),
            ...$figures,
            'net_previous' => $previous,
            'monthly' => $monthly,
            'operator_fee_rates' => config('rapidpharma.operator_fees'),
        ]]);
    }

    /** Journal des mouvements d'argent : paiements reçus, recherches débitées des porte-monnaie, recrédits. */
    public function transactions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'period' => ['nullable', 'in:month,quarter,all'],
            'type' => ['nullable', 'in:cash_in,revenue,recredit,payout'],
        ]);
        [$from, $to] = $this->range($data['month'] ?? now()->format('Y-m'), $data['period'] ?? 'month');

        $payments = DB::table('payments')->where('status', 'success')->where('paid_at', '>=', $from)->where('paid_at', '<', $to)
            ->selectRaw("'payment' as source, id, ref, client_id, purpose as kind, method, plan, amount, fee, paid_at as at, case when method = 'wallet' then 'revenue' else 'cash_in' end as type");
        $moves = DB::table('wallet_transactions')->whereIn('type', ['search', 'recredit'])->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("'wallet' as source, id, reference as ref, client_id, type as kind, 'wallet' as method, null as plan, amount, null as fee, created_at as at, case when type = 'recredit' then 'recredit' else 'revenue' end as type");
        $payouts = DB::table('payouts')->where('status', '!=', 'cancelled')->whereRaw('coalesce(paid_at, created_at) >= ?', [$from])->whereRaw('coalesce(paid_at, created_at) < ?', [$to])
            ->selectRaw("'payout' as source, id, ref, null as client_id, status as kind, 'bank' as method, null as plan, amount, null as fee, coalesce(paid_at, created_at) as at, 'payout' as type");
        $all = DB::query()->fromSub($payments->unionAll($moves)->unionAll($payouts), 't');

        $counts = (clone $all)->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
        $page = (clone $all)->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))->orderByDesc('at')->orderByDesc('id')->paginate(30)->withQueryString();
        $clients = Client::whereIn('id', $page->pluck('client_id')->unique())->get(['id', 'public_id', 'nom', 'prenoms', 'anonymized_at'])->keyBy('id');
        $rates = config('rapidpharma.operator_fees');

        return response()->json([
            'data' => $page->getCollection()->map(function ($t) use ($clients, $rates) {
                $c = $clients[$t->client_id] ?? null;

                return [
                    'ref' => $t->source === 'wallet' ? 'TX-'.$t->id : $t->ref, // paiement ou virement : leur propre référence
                    'at' => Carbon::parse($t->at)->toIso8601String(),
                    'kind' => $t->kind,
                    'plan' => $t->plan,
                    'reference' => $t->source === 'wallet' ? $t->ref : null,
                    'client' => $c ? ['id' => $c->public_id, 'name' => $c->anonymized_at ? 'Compte supprimé' : trim($c->prenoms.' '.$c->nom)] : null,
                    'method' => $t->method,
                    'type' => $t->type,
                    'amount' => match ($t->source) {
                        'wallet', 'payout' => -(int) $t->amount, default => (int) $t->amount
                    }, // vu de RapidPharma : une recherche est un revenu, un recrédit une sortie
                    'fee' => $t->type === 'cash_in' ? ($t->fee !== null ? (int) $t->fee : (int) round($t->amount * ($rates[$t->method] ?? 0) / 100)) : null,
                    'fee_estimated' => $t->type === 'cash_in' && $t->fee === null,
                ];
            }),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => ['all' => (int) $counts->sum(), 'cash_in' => (int) ($counts['cash_in'] ?? 0), 'revenue' => (int) ($counts['revenue'] ?? 0), 'recredit' => (int) ($counts['recredit'] ?? 0), 'payout' => (int) ($counts['payout'] ?? 0)],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} début inclus, fin exclue */
    private function range(string $month, string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);

        return match ($period) {
            'quarter' => [$start->copy()->subMonthsNoOverflow(2), $start->copy()->addMonth()],
            'all' => [Carbon::create(2020), $start->copy()->addMonth()],
            default => [$start, $start->copy()->addMonth()],
        };
    }

    /** Revenu reconnu sur la période : recherches (moins recrédits), abonnements, part des frais de réservation. */
    private function revenue(Carbon $from, Carbon $to): array
    {
        $in = fn (Builder $q, string $column = 'created_at') => $q->where($column, '>=', $from)->where($column, '<', $to);
        $searches = -(int) $in(WalletTransaction::where('type', 'search'))->sum('amount') - (int) $in(WalletTransaction::where('type', 'recredit'))->where('reference', 'like', 'RQ-%')->sum('amount');

        return [
            'searches' => $searches,
            'subscriptions' => (int) $in(Payment::where('purpose', 'subscription')->where('status', 'success'), 'paid_at')->sum('amount'),
            'reservation_fees' => (int) $in(Reservation::query(), 'paid_at')->where(fn ($s) => $s->where('status', 'picked')->orWhere(fn ($k) => $k->where('status', 'expired')->whereNotNull('confirmed_at')))->sum('fee_platform'),
        ];
    }

    private function figures(Carbon $from, Carbon $to): array
    {
        $in = fn (Builder $q, string $column = 'created_at') => $q->where($column, '>=', $from)->where($column, '<', $to);

        $moves = fn (string $type) => $in(WalletTransaction::where('type', $type));
        $searchRecredits = (int) $moves('recredit')->where('reference', 'like', 'RQ-%')->sum('amount');
        $feeRecredits = (int) $moves('recredit')->where('reference', 'like', 'PAY-%')->sum('amount');
        $goodwill = (int) $moves('recredit')->whereNotNull('admin_id')->where('reference', 'not like', 'RQ-%')->where('reference', 'not like', 'PAY-%')->sum('amount');

        $earned = fn () => $in(Reservation::query(), 'paid_at')->where(fn ($s) => $s->where('status', 'picked')->orWhere(fn ($k) => $k->where('status', 'expired')->whereNotNull('confirmed_at')));
        $pending = $in(Reservation::query(), 'paid_at')->whereIn('status', ['to_confirm', 'to_pickup']);

        $searches = -(int) $moves('search')->sum('amount');
        $subscriptions = (int) $in(Payment::where('purpose', 'subscription')->where('status', 'success'), 'paid_at')->sum('amount');
        $platformFees = (int) $earned()->sum('fee_platform');

        $paid = $in(Payment::where('status', 'success'), 'paid_at');
        $byMethod = (clone $paid)->toBase()->selectRaw('method, sum(amount) as total, count(*) as n, sum(fee) as fees, sum(case when fee is null then 1 else 0 end) as estimated')->groupBy('method')->get()->keyBy('method');
        $rates = config('rapidpharma.operator_fees');
        $operatorFees = PayoutService::operatorFees(clone $paid);
        $gross = (int) $byMethod->except('wallet')->sum('total');
        $refunded = $in(Payment::where('status', 'refunded'), 'updated_at');
        $recredits = ['amount' => $searchRecredits + $feeRecredits + $goodwill + (int) (clone $refunded)->sum('amount'),
            'recredits' => $in(WalletTransaction::where('type', 'recredit'))->count(), 'refunds' => (clone $refunded)->count()];
        $revenueTotal = $searches - $searchRecredits + $subscriptions + $platformFees - $goodwill;
        $plans = (clone $paid)->where('purpose', 'subscription')->toBase()->selectRaw('plan, sum(amount) as total')->groupBy('plan')->pluck('total', 'plan');

        return [
            'gross' => $gross,
            'operator_fees' => $operatorFees,
            // Part des frais estimée au taux de la configuration : l'opérateur n'a pas donné les frais réels.
            'operator_fees_estimated' => (int) $byMethod->except('wallet')->sum('estimated') > 0,
            'payouts' => ['paid' => (int) $in(Payout::where('status', 'paid'), 'paid_at')->sum('amount'), 'requested' => (int) Payout::where('status', 'requested')->sum('amount')],
            'recredits' => $recredits,
            'net' => $revenueTotal - $operatorFees,
            'by_source' => array_values(array_filter([
                ...collect(Plans::all())->map(fn ($p, $k) => ['key' => $k, 'label' => 'Abonnements '.mb_strtolower($p['label']).'s', 'amount' => (int) ($plans[$k] ?? 0)])->reverse()->values()->all(),
                ['key' => 'searches', 'label' => 'Recherches à l’usage', 'amount' => $searches - $searchRecredits],
                $platformFees ? ['key' => 'reservation_fees', 'label' => 'Frais de réservation', 'amount' => $platformFees] : null,
            ])),
            'by_operator' => collect(self::METHODS)->map(fn ($m) => ['method' => $m, 'amount' => (int) ($byMethod[$m]->total ?? 0), 'count' => (int) ($byMethod[$m]->n ?? 0), 'fee_rate' => $m === 'wallet' ? null : ($rates[$m] ?? null)])->all(),
            // Argent reçu par mobile money ; le reste circule dans les porte-monnaie.
            'cash_in' => [
                'recharges' => (int) $in(Payment::where('purpose', 'recharge')->where('status', 'success'), 'paid_at')->sum('amount'),
                'direct' => (int) $in(Payment::whereIn('purpose', ['subscription', 'reservation_fee'])->where('method', '!=', 'wallet')->where('status', 'success'), 'paid_at')->sum('amount'),
            ],
            'revenue' => [
                'searches' => $searches - $searchRecredits,
                'subscriptions' => $subscriptions,
                'reservation_fees' => $platformFees,
                'goodwill' => -$goodwill,
                'total' => $searches - $searchRecredits + $subscriptions + $platformFees - $goodwill,
            ],
            'details' => [
                'searches_paid' => $searches,
                'searches_recredited' => $searchRecredits,
                'fees_recredited' => $feeRecredits,
                'fees_pending' => (int) (clone $pending)->sum('fee'),
            ],
            'pharmacies_due' => [
                'total' => (int) $earned()->sum('fee_pharmacy'),
                'by_pharmacy' => $earned()->with('pharmacy:id,code,name')->selectRaw('pharmacy_id, count(*) as reservations, sum(fee_pharmacy) as due')->groupBy('pharmacy_id')->orderByDesc('due')->get()
                    ->map(fn (Reservation $r) => ['code' => $r->pharmacy->code, 'name' => $r->pharmacy->name, 'reservations' => (int) $r->reservations, 'due' => (int) $r->due]),
            ],
            // Soldes des porte-monnaie aujourd'hui : dus aux patients.
            'wallets_balance' => (int) Client::sum('wallet'),
        ];
    }
}
