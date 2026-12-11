<?php

namespace App\Payments;

use App\Http\Controllers\JekoWebhookController;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Faux Jeko, car Jeko n'a pas d'environnement de test. Interdit en production.
 * Une page remplace l'opérateur ; un paiement réussi envoie la même confirmation signée que Jeko, un échec n'envoie rien.
 */
class SimulatedGateway implements PaymentGateway
{
    public const METHODS = ['orange_money' => 'orange', 'mtn_momo' => 'mtn', 'moov_money' => 'moov', 'wave' => 'wave'];

    /** Issues proposées par la page. */
    public const OUTCOMES = [
        'success' => 'Payer',
        'failed' => 'Refuser (solde insuffisant)',
        'success_twice' => 'Payer, confirmation reçue deux fois',
        'success_silent' => 'Payer, confirmation perdue',
        'expired' => 'Laisser expirer',
    ];

    private const SECRET = 'simulateur';

    public static function enabled(): bool
    {
        return config('rapidpharma.payments.driver') === 'simulator' && ! app()->isProduction();
    }

    /** Secret des confirmations : celui de Jeko, ou celui du simulateur. Null : toute confirmation est refusée. */
    public static function webhookSecret(): ?string
    {
        return self::enabled() ? self::SECRET : config('rapidpharma.payments.webhook_secret');
    }

    public function start(Payment $payment): array
    {
        $id = (string) Str::uuid();
        $this->save($id, [
            'reference' => $payment->ref,
            'method' => $payment->method,
            'amount_cents' => $payment->amount * 100,
            'status' => 'pending',
            'reason' => null,
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);

        return ['id' => $id, 'url' => route('simulator.payment', $id)];
    }

    public function find(Payment $payment): array
    {
        $request = $this->get($payment->provider_ref) ?? ['status' => 'error', 'reason' => 'EXPIRED', 'amount_cents' => $payment->amount * 100];

        return ['status' => $request['status'], 'reason' => $request['reason'], 'amount_cents' => $request['amount_cents'], 'phone' => null];
    }

    public function get(string $id): ?array
    {
        $request = Cache::get("simulated-payment:{$id}");
        if ($request && $request['status'] === 'pending' && $request['expires_at'] <= now()->timestamp) {
            $request = ['status' => 'error', 'reason' => 'EXPIRED'] + $request;
        }

        return $request;
    }

    /** @return list<int> codes HTTP reçus en réponse aux confirmations envoyées */
    public function finish(string $id, string $outcome): array
    {
        $request = $this->get($id);
        $paid = str_starts_with($outcome, 'success');
        $this->save($id, ['status' => $paid ? 'success' : 'error', 'reason' => $paid ? null : strtoupper($outcome)] + $request);

        $deliveries = ['success' => 1, 'success_twice' => 2][$outcome] ?? 0;
        $transaction = (string) Str::uuid();

        return array_map(fn () => $this->confirm($id, $transaction, $request), $deliveries ? range(1, $deliveries) : []);
    }

    private function confirm(string $id, string $transaction, array $request): int
    {
        $body = json_encode([
            'id' => $transaction,
            'amount' => ['amount' => $request['amount_cents'], 'currency' => 'XOF'],
            'fees' => ['amount' => 0, 'currency' => 'XOF'],
            'status' => 'success',
            'counterpartLabel' => 'Patient simulé',
            'counterpartIdentifier' => '+2250700000000',
            'paymentMethod' => self::METHODS[$request['method']],
            'transactionType' => 'payment',
            'executedAt' => now()->format('Y-m-d H:i:s'),
            'transactionDetails' => ['id' => $id, 'reference' => $request['reference']],
        ]);
        $call = Request::create(route('webhooks.jeko'), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_JEKO_EVENT' => 'TRANSACTION_COMPLETED',
            'HTTP_JEKO_SIGNATURE' => hash_hmac('sha256', $body, self::SECRET),
        ], content: $body);

        // Appel direct : `php artisan serve` ne peut pas s'appeler lui-même.
        return app()->call([app(JekoWebhookController::class), '__invoke'], ['request' => $call])->getStatusCode();
    }

    private function save(string $id, array $request): void
    {
        Cache::put("simulated-payment:{$id}", $request, now()->addDays(2));
    }
}
