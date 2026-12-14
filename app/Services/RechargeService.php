<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\Payment;
use App\Notifications\NotificationType;
use App\Payments\PaymentGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Recharge du porte-monnaie par mobile money. Le solde n'augmente qu'une fois le paiement confirmé par le prestataire. */
class RechargeService
{
    /** Une demande restée sans page de paiement est abandonnée après ce délai, en minutes. */
    private const ABANDON_AFTER = 30;

    public function __construct(private WalletService $wallet) {}

    /** @return array{0: Payment, 1: string} le paiement en attente et la page à ouvrir */
    public function start(Client $client, int $amount, string $method): array
    {
        $payment = $client->payments()->create(['ref' => $this->wallet->newRef(), 'purpose' => 'recharge', 'method' => $method, 'amount' => $amount, 'status' => 'pending']);

        try {
            ['id' => $id, 'url' => $url] = $this->gateway()->start($payment);
        } catch (Throwable $e) {
            report($e);
            $this->fail($payment, 'not_started', notify: false);

            throw new ApiException(503, 'payment_unavailable', "Le paiement mobile est indisponible pour le moment. Vous n'avez pas été débité.");
        }
        $payment->update(['provider_ref' => $id]);

        return [$payment, $url];
    }

    /** Demande son état au prestataire : il ne prévient pas d'un échec, et une confirmation peut se perdre. */
    public function check(Payment $payment): void
    {
        if (! $payment->provider_ref) {
            if ($payment->created_at->lte(now()->subMinutes(self::ABANDON_AFTER))) {
                $this->fail($payment, 'not_started');
            }

            return;
        }

        $state = $this->gateway()->find($payment);
        match ($state['status']) {
            'success' => $this->succeed($payment, $state['amount_cents'], $state['phone']),
            'error' => $this->fail($payment, strtolower($state['reason'] ?? 'failed')),
            default => null,
        };
    }

    /** L'application relit souvent une recharge en attente : le prestataire n'est interrogé que toutes les 5 secondes. */
    public function refresh(Payment $payment): Payment
    {
        if ($payment->status === 'pending' && Cache::add("payment-check:{$payment->id}", true, 5)) {
            rescue(fn () => $this->check($payment));
        }

        return $payment->refresh();
    }

    /** Crédite le solde une seule fois. Accepte aussi une demande expirée : l'opérateur peut valider en retard. */
    /** @param  ?int  $fee  frais prélevés par l'opérateur, en FCFA, quand il les donne */
    public function succeed(Payment $payment, int $amountCents, ?string $phone = null, ?string $providerRef = null, ?int $fee = null): void
    {
        if ($amountCents !== $payment->amount * 100) {
            Log::error('Recharge : montant confirmé différent du montant demandé.', ['ref' => $payment->ref, 'demandé' => $payment->amount * 100, 'confirmé' => $amountCents]);

            return;
        }

        DB::transaction(function () use ($payment, $phone, $providerRef, $fee) {
            $client = Client::lockForUpdate()->findOrFail($payment->client_id); // même ordre que la suppression de compte
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            if (! in_array($payment->status, ['pending', 'failed'], true)) {
                return;
            }

            $payment->update([
                'status' => 'success',
                'paid_at' => now(),
                'failure_reason' => null,
                'provider_ref' => $payment->provider_ref ?? $providerRef,
                'fee' => $fee,
                'phone' => $client->anonymized_at ? null : $phone,
            ]);
            $this->wallet->credit($client, $payment->amount, 'recharge', $payment->ref);
            if ($client->anonymized_at) {
                Log::warning('Recharge confirmée après la suppression du compte.', ['ref' => $payment->ref]);

                return;
            }
            $client->inform(NotificationType::WalletRecharged, 'Porte-monnaie rechargé', number_format($payment->amount, 0, ',', ' ').' FCFA ont été ajoutés à votre porte-monnaie.', ['payment' => $payment->ref, 'amount' => $payment->amount]);
        }, 3);
    }

    private function fail(Payment $payment, string $reason, bool $notify = true): void
    {
        $changed = Payment::whereKey($payment->id)->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => $reason]);
        if ($changed) {
            $this->watchFailures();
        }
        $client = $payment->client()->first();
        if ($changed && $notify && ! $client->anonymized_at) {
            $client->inform(NotificationType::WalletRechargeFailed, 'Recharge non aboutie', "Votre recharge de {$payment->amount} FCFA n'a pas abouti. Vous pouvez réessayer.", ['payment' => $payment->ref]);
        }
    }

    /** Plus de 5 % d'échecs sur la dernière heure (10 paiements au moins) : alerte, une fois par heure. */
    private function watchFailures(): void
    {
        $hour = Payment::where('method', '!=', 'wallet')->where('updated_at', '>=', now()->subHour())->whereIn('status', ['success', 'failed'])
            ->selectRaw("COUNT(*) AS n, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")->first();
        if ($hour->n >= 10 && $hour->failed / $hour->n > 0.05 && Cache::add('payment-failure-alert', true, now()->addHour())) {
            AdminNotifier::notify('pay', 'Échecs de paiement en hausse', round(100 * $hour->failed / $hour->n).' % d’échecs sur la dernière heure ('.$hour->failed.' sur '.$hour->n.')', ['screen' => 'payments']);
        }
    }

    private function gateway(): PaymentGateway
    {
        return app(PaymentGateway::class);
    }
}
