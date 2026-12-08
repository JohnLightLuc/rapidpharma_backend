<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use Illuminate\Support\Facades\DB;

/** Le solde et son historique changent toujours ensemble. */
class WalletService
{
    public function debit(Client $client, int $amount, string $type, string $reference): void
    {
        $this->move($client, -$amount, $type, $reference);
    }

    public function credit(Client $client, int $amount, string $type, string $reference): void
    {
        $this->move($client, $amount, $type, $reference);
    }

    private function move(Client $client, int $amount, string $type, string $reference): void
    {
        if ($amount === 0) {
            return;
        }
        DB::transaction(function () use ($client, $amount, $type, $reference) {
            $wallet = Client::lockForUpdate()->findOrFail($client->id)->wallet;
            if ($wallet + $amount < 0) {
                throw new ApiException(402, 'wallet_insufficient', 'Votre solde est insuffisant. Rechargez votre porte-monnaie.', ['amount' => -$amount, 'wallet' => $wallet]);
            }
            $client->forceFill(['wallet' => $wallet])->syncOriginalAttribute('wallet');
            $client->update(['wallet' => $wallet + $amount]);
            $client->walletTransactions()->create(compact('type', 'amount', 'reference'));
        });
    }
}
