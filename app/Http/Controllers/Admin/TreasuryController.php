<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Trésorerie d'un mois (module `treso`), en FCFA.
 * Une part de frais est acquise quand la réservation est retirée, ou confirmée puis non retirée ; refusée, elle est recréditée.
 */
class TreasuryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']], ['month.date_format' => 'Entrez un mois au format AAAA-MM.'])['month'] ?? now()->format('Y-m');
        $from = Carbon::createFromFormat('!Y-m', $month);
        $to = $from->copy()->addMonth();
        $in = fn (Builder $q, string $column = 'created_at') => $q->where($column, '>=', $from)->where($column, '<', $to);

        $moves = fn (string $type) => $in(WalletTransaction::where('type', $type));
        $searchRecredits = (int) $moves('recredit')->where('reference', 'like', 'RQ-%')->sum('amount');
        $feeRecredits = (int) $moves('recredit')->where('reference', 'like', 'PAY-%')->sum('amount');
        $goodwill = (int) $moves('recredit')->whereNotNull('admin_id')->where('reference', 'not like', 'RQ-%')->where('reference', 'not like', 'PAY-%')->sum('amount');

        $earned = fn () => $in(Reservation::query(), 'paid_at')->where(fn ($s) => $s->where('status', 'picked')->orWhere(fn ($k) => $k->where('status', 'expired')->whereNotNull('confirmed_at')));
        $pending = $in(Reservation::query(), 'paid_at')->whereIn('status', ['to_confirm', 'to_pickup']);

        $searches = -(int) $moves('search')->sum('amount');
        $subscriptions = (int) $in(Payment::where('purpose', 'subscription')->where('status', 'success'), 'paid_at')->sum('amount');
        $platformFees = (int) $earned()->sum('fee_platform');

        return response()->json(['data' => [
            'month' => $month,
            // Argent reçu par mobile money ; le reste circule dans les porte-monnaie.
            'cash_in' => [
                'recharges' => (int) $in(Payment::where('purpose', 'recharge')->where('status', 'success'), 'paid_at')->sum('amount'),
                'direct' => (int) $in(Payment::whereIn('purpose', ['subscription', 'reservation_fee'])->where('method', '!=', 'wallet')->where('status', 'success'), 'paid_at')->sum('amount'),
            ],
            'revenue' => [
                'searches' => $searches - $searchRecredits,
                'subscriptions' => $subscriptions,
                'reservation_fees' => $platformFees,
                'goodwill' => -$goodwill,
                'total' => $searches - $searchRecredits + $subscriptions + $platformFees - $goodwill,
            ],
            'details' => [
                'searches_paid' => $searches,
                'searches_recredited' => $searchRecredits,
                'fees_recredited' => $feeRecredits,
                'fees_pending' => (int) (clone $pending)->sum('fee'),
            ],
            'pharmacies_due' => [
                'total' => (int) $earned()->sum('fee_pharmacy'),
                'by_pharmacy' => $earned()->with('pharmacy:id,code,name')->selectRaw('pharmacy_id, count(*) as reservations, sum(fee_pharmacy) as due')->groupBy('pharmacy_id')->orderByDesc('due')->get()
                    ->map(fn (Reservation $r) => ['code' => $r->pharmacy->code, 'name' => $r->pharmacy->name, 'reservations' => (int) $r->reservations, 'due' => (int) $r->due]),
            ],
            // Soldes des porte-monnaie aujourd'hui : dus aux patients.
            'wallets_balance' => (int) Client::sum('wallet'),
        ]]);
    }
}
