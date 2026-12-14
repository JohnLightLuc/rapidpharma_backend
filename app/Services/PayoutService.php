<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Reservation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Virements vers le compte de la société. Le solde disponible est l'argent reçu par mobile money, moins les frais
 * des opérateurs, les remboursements, ce qui reste dû aux patients (porte-monnaie) et aux pharmacies, et les virements déjà demandés.
 */
class PayoutService
{
    public function available(): array
    {
        $received = Payment::where('status', 'success')->where('method', '!=', 'wallet');
        $gross = (int) (clone $received)->sum('amount');
        $fees = self::operatorFees(clone $received);
        $refunds = (int) Payment::where('status', 'refunded')->where('method', '!=', 'wallet')->sum('amount');
        $wallets = (int) Client::sum('wallet');
        $pharmacies = (int) Reservation::where(fn ($s) => $s->where('status', 'picked')->orWhere(fn ($k) => $k->where('status', 'expired')->whereNotNull('confirmed_at')))->sum('fee_pharmacy');
        $paid = (int) Payout::where('status', 'paid')->sum('amount');
        $requested = (int) Payout::where('status', 'requested')->sum('amount');

        return [
            'available' => max(0, $gross - $fees - $refunds - $wallets - $pharmacies - $paid - $requested),
            'received' => $gross,
            'operator_fees' => $fees,
            'refunds' => $refunds,
            'wallets' => $wallets,
            'pharmacies_due' => $pharmacies,
            'paid_out' => $paid,
            'requested' => $requested,
        ];
    }

    public function request(Admin $admin, int $amount, ?string $note): Payout
    {
        return Cache::lock('payouts', 10)->block(5, function () use ($admin, $amount, $note) {
            if ($amount > ($available = $this->available()['available'])) {
                throw new ApiException(422, 'payout_above_available', 'Le montant dépasse le solde disponible ('.number_format($available, 0, ',', ' ').' F).');
            }
            $payout = Payout::create(['ref' => $this->ref(), 'amount' => $amount, 'note' => $note, 'requested_by' => $admin->id])->refresh();
            $admin->audit('Demande de virement', $payout->ref, ['amount' => $amount]);
            AdminNotifier::notify('treso', 'Virement demandé', number_format($amount, 0, ',', ' ')." F · {$payout->ref} · par {$admin->name}", ['screen' => 'treasury', 'ref' => $payout->ref], $admin);

            return $payout;
        });
    }

    public function markPaid(Admin $admin, Payout $payout, string $bankReference): Payout
    {
        return DB::transaction(function () use ($admin, $payout, $bankReference) {
            $payout = Payout::lockForUpdate()->findOrFail($payout->id);
            if ($payout->status !== 'requested') {
                throw new ApiException(409, 'payout_closed', 'Ce virement est déjà '.($payout->status === 'paid' ? 'exécuté' : 'annulé').'.');
            }
            $payout->update(['status' => 'paid', 'bank_reference' => $bankReference, 'handled_by' => $admin->id, 'paid_at' => now()]);
            $admin->audit('Virement exécuté', $payout->ref, ['amount' => $payout->amount, 'bank_reference' => $bankReference]);
            AdminNotifier::notify('treso', 'Virement exécuté', number_format($payout->amount, 0, ',', ' ')." F · {$payout->ref} · {$bankReference}", ['screen' => 'treasury', 'ref' => $payout->ref], $admin);

            return $payout;
        });
    }

    public function cancel(Admin $admin, Payout $payout): Payout
    {
        return DB::transaction(function () use ($admin, $payout) {
            $payout = Payout::lockForUpdate()->findOrFail($payout->id);
            if ($payout->status !== 'requested') {
                throw new ApiException(409, 'payout_closed', 'Seul un virement en attente peut être annulé.');
            }
            $payout->update(['status' => 'cancelled', 'handled_by' => $admin->id]);
            $admin->audit('Virement annulé', $payout->ref, ['amount' => $payout->amount]);

            return $payout;
        });
    }

    /** Frais réels donnés par l'opérateur, sinon estimés au taux de la configuration. */
    public static function operatorFees($payments): int
    {
        $rates = config('rapidpharma.operator_fees');

        return (int) $payments->toBase()->selectRaw('method, SUM(COALESCE(fee, 0)) AS known, SUM(CASE WHEN fee IS NULL THEN amount ELSE 0 END) AS estimated')->groupBy('method')->get()
            ->sum(fn ($m) => (int) $m->known + (int) round($m->estimated * ($rates[$m->method] ?? 0) / 100));
    }

    private function ref(): string
    {
        $prefix = 'VIR-'.now()->format('ym').'-';
        $last = Payout::where('ref', 'like', $prefix.'%')->orderByDesc('ref')->value('ref');

        return $prefix.str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
