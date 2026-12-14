<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\RechargeService;
use App\Support\RechargeSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Recharge du porte-monnaie par mobile money. */
class RechargeController extends Controller
{
    private const FAILURES = [
        'failed' => "L'opérateur a refusé le paiement. Vérifiez votre solde et réessayez.",
        'expired' => "Le paiement n'a pas été validé à temps. Vous pouvez réessayer.",
        'not_started' => "Le paiement n'a pas pu commencer. Vous pouvez réessayer.",
    ];

    public function __construct(private RechargeService $recharges) {}

    public function store(Request $request): JsonResponse
    {
        $limits = RechargeSettings::all();
        $data = $request->validate([
            'amount' => ['required', 'integer', "between:{$limits['min']},{$limits['max']}"],
            'method' => ['required', 'string', Rule::in(array_keys($limits['methods']))],
        ]);
        [$payment, $url] = $this->recharges->start($request->user(), (int) $data['amount'], $data['method']);

        return response()->json(['data' => $this->format($payment) + ['payment_url' => $url]], 201);
    }

    /** À relire au retour de la page de paiement : ce retour ne prouve pas que le paiement a réussi. */
    public function show(Request $request, string $ref): JsonResponse
    {
        $payment = $request->user()->payments()->where('purpose', 'recharge')->where('ref', $ref)->firstOrFail();
        $payment = $this->recharges->refresh($payment);

        return response()->json(['data' => $this->format($payment), 'wallet' => $request->user()->refresh()->wallet]);
    }

    private function format(Payment $payment): array
    {
        return [
            'ref' => $payment->ref,
            'amount' => $payment->amount,
            'method' => $payment->method,
            'status' => $payment->status,
            'failure' => $payment->status === 'failed' ? ['code' => $payment->failure_reason, 'message' => self::FAILURES[$payment->failure_reason] ?? self::FAILURES['failed']] : null,
            'created_at' => $payment->created_at->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
        ];
    }
}
