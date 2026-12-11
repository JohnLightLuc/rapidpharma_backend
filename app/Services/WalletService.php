<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Le solde et son historique changent toujours ensemble. */
class WalletService
{
    /** Paiement avec le solde ; `purpose` sert aussi de type de mouvement. */
    public function pay(Client $client, int $amount, string $purpose, array $data = []): Payment
    {
        return DB::transaction(function () use ($client, $amount, $purpose, $data) {
            $payment = $client->payments()->create($data + ['ref' => $this->newRef(), 'purpose' => $purpose, 'method' => 'wallet', 'amount' => $amount, 'status' => 'success', 'paid_at' => now()]);
            $this->debit($client, $amount, $purpose, $payment->ref);

            return $payment;
        });
    }

    public function debit(Client $client, int $amount, string $type, string $reference): void
    {
        $this->move($client, -$amount, $type, $reference);
    }

    /** $by : administrateur à l'origine du mouvement, s'il n'est pas automatique. */
    public function credit(Client $client, int $amount, string $type, string $reference, ?Admin $by = null): void
    {
        $this->move($client, $amount, $type, $reference, $by);
    }

    /** Référence unique d'un paiement. */
    public function newRef(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $ref = 'PAY-'.now()->format('ymd').'-'.random_int(100000, 999999);
            if (! Payment::where('ref', $ref)->exists()) {
                return $ref;
            }
        }

        throw new RuntimeException('Aucune référence de paiement libre.');
    }

    private function move(Client $client, int $amount, string $type, string $reference, ?Admin $by = null): void
    {
        if ($amount === 0) {
            return;
        }
        DB::transaction(function () use ($client, $amount, $type, $reference, $by) {
            $wallet = Client::lockForUpdate()->findOrFail($client->id)->wallet;
            if ($wallet + $amount < 0) {
                throw new ApiException(402, 'wallet_insufficient', 'Votre solde est insuffisant. Rechargez votre porte-monnaie.', ['amount' => -$amount, 'wallet' => $wallet]);
            }
            $client->forceFill(['wallet' => $wallet])->syncOriginalAttribute('wallet');
            $client->update(['wallet' => $wallet + $amount]);
            $client->walletTransactions()->create(compact('type', 'amount', 'reference') + ['admin_id' => $by?->id]);
        });
    }
}
