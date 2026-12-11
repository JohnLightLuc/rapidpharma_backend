<?php

namespace App\Http\Controllers;

use App\Payments\SimulatedGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Page de paiement du simulateur. Répond 404 en production ou avec un vrai prestataire. */
class PaymentSimulatorController extends Controller
{
    public function show(string $id, SimulatedGateway $simulator): Response
    {
        return $this->page($id, $this->payment($id, $simulator));
    }

    public function finish(Request $request, string $id, SimulatedGateway $simulator): Response|JsonResponse
    {
        $payment = $this->payment($id, $simulator);
        $outcome = $request->validate(['outcome' => ['required', Rule::in(array_keys(SimulatedGateway::OUTCOMES))]])['outcome'];
        // Comme chez Jeko, une demande expirée peut encore être validée en retard.
        $open = $payment['status'] === 'pending' || ($payment['reason'] === 'EXPIRED' && str_starts_with($outcome, 'success'));
        abort_unless($open, 409, 'Ce paiement simulé est déjà terminé.');

        $webhooks = $simulator->finish($id, $outcome);
        $payment = $simulator->get($id);

        return $request->expectsJson()
            ? response()->json(['data' => ['ref' => $payment['reference'], 'status' => $payment['status'], 'reason' => $payment['reason'], 'webhooks' => $webhooks]])
            : $this->page($id, $payment);
    }

    private function payment(string $id, SimulatedGateway $simulator): array
    {
        abort_unless(SimulatedGateway::enabled(), 404);

        return $simulator->get($id) ?? abort(404, 'Paiement simulé introuvable.');
    }

    private function page(string $id, array $payment): Response
    {
        $return = config('rapidpharma.payments.return_url');
        $query = http_build_query(['ref' => $payment['reference'], 'result' => $payment['status'] === 'success' ? 'success' : 'error']);

        return response()->view('simulator.payment', [
            'id' => $id,
            'payment' => $payment,
            'outcomes' => SimulatedGateway::OUTCOMES,
            'method' => config('rapidpharma.recharge.methods')[$payment['method']],
            'return' => $return.(str_contains($return, '?') ? '&' : '?').$query,
        ]);
    }
}
