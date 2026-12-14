<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Paiements des patients, par mobile money ou porte-monnaie (module `pays`). Lecture seule. */
class PaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'purpose' => ['nullable', 'in:recharge,subscription,reservation_fee'],
            'method' => ['nullable', 'in:orange_money,mtn_momo,moov_money,wave,wallet'],
            'status' => ['nullable', 'in:pending,success,failed,refunded'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $like = isset($data['q']) ? '%'.addcslashes(str_replace(' ', '', $data['q']), '%_\\').'%' : null;

        $query = fn (bool $byStatus = true) => Payment::query()
            ->when($like, fn (Builder $q) => $q->where(fn ($w) => $w->whereAny(['ref', 'provider_ref', 'phone'], 'like', $like)->orWhereHas('client', fn ($c) => $c->whereAny(['public_id', 'phone'], 'like', $like))))
            ->when($data['purpose'] ?? null, fn ($q, $v) => $q->where('purpose', $v))
            ->when($data['method'] ?? null, fn ($q, $v) => $q->where('method', $v))
            ->when($byStatus ? ($data['status'] ?? null) : null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()));

        $page = $query()->with('client')->latest('id')->paginate(30)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map($this->format(...)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            // Montant encaissé parmi les paiements filtrés.
            'total_success' => (int) $query()->where('status', 'success')->sum('amount'),
            // Nombre par état, avec les autres filtres.
            'counts' => ['all' => $query(false)->count()] + collect(['success', 'pending', 'failed', 'refunded'])->mapWithKeys(fn ($st) => [$st => 0])
                ->merge($query(false)->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n))->all(),
            'summary' => $this->summary(),
        ]);
    }

    /** Chiffres du mois en cours, tous paiements confondus. */
    private function summary(): array
    {
        $month = Payment::where('created_at', '>=', today()->startOfMonth());
        $recharges = (clone $month)->where('purpose', 'recharge')->where('status', 'success');
        $done = (clone $month)->whereIn('status', ['success', 'failed']);
        $byMethod = (clone $done)->where('method', '!=', 'wallet')->toBase()->selectRaw("method, sum(case when status = 'failed' then 1 else 0 end) as failed, count(*) as n")->groupBy('method')->get()
            ->map(fn ($m) => ['method' => $m->method, 'rate' => $m->n ? round($m->failed / $m->n * 100, 1) : 0])->sortByDesc('rate')->values();
        $total = (clone $done)->count();

        return [
            'cash_in' => (int) (clone $month)->where('status', 'success')->where('method', '!=', 'wallet')->sum('amount'),
            'recharges' => (clone $recharges)->count(),
            'recharge_common' => (int) ((clone $recharges)->toBase()->selectRaw('amount, count(*) as n')->groupBy('amount')->orderByDesc('n')->value('amount') ?? 0),
            'subscriptions' => (clone $month)->where('purpose', 'subscription')->where('status', 'success')->count(),
            'failure_rate' => $total ? round((clone $done)->where('status', 'failed')->count() / $total * 100, 1) : 0,
            'worst_method' => $byMethod->first(),
        ];
    }

    public function show(Payment $payment): JsonResponse
    {
        $payment->load('client', 'subscription', 'reservation.pharmacy:id,code,name', 'reservation.search:id,ref');

        return response()->json(['data' => $this->format($payment) + [
            'provider_ref' => $payment->provider_ref,
            'phone' => $payment->phone,
            'failure_reason' => $payment->failure_reason,
            'subscription' => ($sub = $payment->subscription) ? ['plan' => $sub->plan, 'status' => $sub->status, 'ends_at' => $sub->ends_at->toDateString()] : null,
            'reservation' => $payment->reservation ? ['pharmacy' => $payment->reservation->pharmacy->only('code', 'name'), 'status' => $payment->reservation->status, 'search' => $payment->reservation->search->ref] : null,
        ]]);
    }

    private function format(Payment $p): array
    {
        return [
            'ref' => $p->ref,
            'client' => ['id' => $p->client->public_id, 'name' => $p->client->anonymized_at ? 'Compte supprimé' : trim($p->client->prenoms.' '.$p->client->nom), 'phone' => $p->client->anonymized_at ? null : $p->client->phone],
            'purpose' => $p->purpose,
            'method' => $p->method,
            'amount' => $p->amount,
            'status' => $p->status,
            'plan' => $p->plan,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'created_at' => $p->created_at->toIso8601String(),
        ];
    }
}
