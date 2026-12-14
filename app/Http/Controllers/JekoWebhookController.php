<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\SimulatedGateway;
use App\Services\RechargeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Confirmation d'un paiement par Jeko. Elle peut arriver plusieurs fois ; Jeko n'en envoie pas pour un échec. */
class JekoWebhookController extends Controller
{
    public function __invoke(Request $request, RechargeService $recharges): JsonResponse
    {
        $secret = SimulatedGateway::webhookSecret();
        $signature = (string) $request->header('Jeko-Signature');
        if (! $secret || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response()->json(['message' => 'Signature invalide.', 'error' => 'invalid_signature'], 401);
        }

        $event = json_decode($request->getContent(), true);
        if ($request->header('Jeko-Event') === 'TRANSACTION_COMPLETED' && data_get($event, 'transactionType') === 'payment' && data_get($event, 'status') === 'success') {
            $this->settle($event, $recharges);
        }

        // Toujours 200 : après 15 échecs de suite, Jeko désactive l'adresse.
        return response()->json(['received' => true]);
    }

    private function settle(array $event, RechargeService $recharges): void
    {
        $id = data_get($event, 'transactionDetails.id');
        $reference = data_get($event, 'transactionDetails.reference');
        $payment = is_string($reference) ? Payment::where('ref', $reference)->where('purpose', 'recharge')->where('method', '!=', 'wallet')->first() : null;

        if (! $payment || ! is_string($id) || ($payment->provider_ref && $payment->provider_ref !== $id) || data_get($event, 'amount.currency') !== 'XOF') {
            Log::warning('Jeko : paiement reçu sans recharge correspondante.', ['reference' => $reference, 'id' => $id]);

            return;
        }

        $fee = data_get($event, 'fees.amount');
        $recharges->succeed($payment, (int) data_get($event, 'amount.amount'), $this->localPhone(data_get($event, 'counterpartIdentifier')), $id, is_numeric($fee) ? (int) round($fee / 100) : null);
    }

    /** +2250701234567 devient 0701234567, comme les autres numéros de la base. */
    private function localPhone(mixed $phone): ?string
    {
        return is_string($phone) && preg_match('/^\+?225(\d{10})$/', $phone, $match) ? $match[1] : null;
    }
}
