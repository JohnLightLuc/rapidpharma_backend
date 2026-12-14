<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payout;
use App\Services\PayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Virements vers le compte de la société : demande, exécution (référence bancaire), annulation. */
class PayoutController extends Controller
{
    public function index(PayoutService $payouts): JsonResponse
    {
        return response()->json([
            'data' => Payout::with('requester:id,name', 'handler:id,name')->latest('id')->limit(50)->get()->map(fn (Payout $p) => $this->present($p)),
            'balance' => $payouts->available(),
        ]);
    }

    public function store(Request $request, PayoutService $payouts): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1000', 'max:100000000'], 'note' => ['nullable', 'string', 'max:300']]);
        $payout = $payouts->request($request->user(), $data['amount'], $data['note'] ?? null);

        return response()->json(['data' => $this->present($payout->load('requester:id,name')), 'balance' => $payouts->available()], 201);
    }

    public function paid(Request $request, Payout $payout, PayoutService $payouts): JsonResponse
    {
        $data = $request->validate(['bank_reference' => ['required', 'string', 'max:80']]);
        $payout = $payouts->markPaid($request->user(), $payout, $data['bank_reference']);

        return response()->json(['data' => $this->present($payout->load('requester:id,name', 'handler:id,name')), 'balance' => $payouts->available()]);
    }

    public function cancel(Request $request, Payout $payout, PayoutService $payouts): JsonResponse
    {
        $payout = $payouts->cancel($request->user(), $payout);

        return response()->json(['data' => $this->present($payout->load('requester:id,name', 'handler:id,name')), 'balance' => $payouts->available()]);
    }

    private function present(Payout $p): array
    {
        return [
            'ref' => $p->ref,
            'amount' => $p->amount,
            'status' => $p->status,
            'note' => $p->note,
            'bank_reference' => $p->bank_reference,
            'requested_by' => $p->requester?->name,
            'handled_by' => $p->handler?->name,
            'created_at' => $p->created_at?->toIso8601String(),
            'paid_at' => $p->paid_at?->toIso8601String(),
        ];
    }
}
