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

        $query = fn () => Payment::query()
            ->when($like, fn (Builder $q) => $q->where(fn ($w) => $w->whereAny(['ref', 'provider_ref', 'phone'], 'like', $like)->orWhereHas('client', fn ($c) => $c->whereAny(['public_id', 'phone'], 'like', $like))))
            ->when($data['purpose'] ?? null, fn ($q, $v) => $q->where('purpose', $v))
            ->when($data['method'] ?? null, fn ($q, $v) => $q->where('method', $v))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()));

        $page = $query()->with('client')->latest('id')->paginate(30)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map($this->format(...)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            // Montant encaissé parmi les paiements filtrés.
            'total_success' => (int) $query()->where('status', 'success')->sum('amount'),
        ]);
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
            'client' => ['id' => $p->client->public_id, 'name' => $p->client->anonymized_at ? 'Compte supprimé' : trim($p->client->prenoms.' '.$p->client->nom)],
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
