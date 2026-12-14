<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\PharmacyUser;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchResponse;
use App\Notifications\NotificationType;
use App\Support\Journal;
use App\Support\ReservationSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Mise de côté : paiement du frais, confirmation, refus, retrait et expiration (RG-50 à RG-55, RO-40 à RO-45).
 * Chaque changement verrouille d'abord la recherche : un seul à la fois par recherche.
 */
class ReservationService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sans 0/O ni 1/I

    public function __construct(private SearchService $searches, private WalletService $wallet) {}

    /** Le frais est pris sur le porte-monnaie et la recherche s'arrête. */
    public function reserve(Client $client, Search $search, SearchResponse $response): Reservation
    {
        $this->searches->close($search);
        $this->expireOverdue($search->reservations()->getQuery());

        $reservation = DB::transaction(function () use ($client, $search, $response) {
            $this->searches->lock($search);
            $this->ensureReservable($search, $response);

            ['fee' => $fee, 'pharmacy_share' => $share, 'hold_hours' => $hours] = ReservationSettings::all();
            $payment = $this->wallet->pay($client, $fee, 'reservation_fee', ['search_response_id' => $response->id]);

            // Arrêt par le patient : les pharmacies qui n'ont pas répondu ne sont pas pénalisées.
            $search->dispatches()->open()->update(['state' => 'expired']);
            $search->update(['status' => 'reserved', 'ended_at' => $search->ended_at ?? now()]);

            $pharmacyFee = (int) round($fee * $share / 100);

            $reservation = $search->reservations()->create([
                'search_response_id' => $response->id,
                'pharmacy_id' => $response->pharmacy_id,
                'client_id' => $client->id,
                'payment_id' => $payment->id,
                'pickup_code' => $this->pickupCode(),
                'fee' => $fee,
                'fee_pharmacy' => $pharmacyFee,
                'fee_platform' => $fee - $pharmacyFee,
                'total_counter' => $response->total,
                'paid_at' => now(),
                'expires_at' => now()->addHours($hours),
            ])->refresh();
            $response->pharmacy->informTeam('retrait', NotificationType::ReservationNew, 'Mise de côté à confirmer',
                'Un patient a réservé ses produits. Confirmez-la au plus vite : elle expire à '.$reservation->expires_at->timezone(config('app.timezone'))->format('H:i').'.',
                ['reservation' => $reservation->id]);

            return $reservation;
        });

        try {
            $this->searches->purge($search);
        } catch (Throwable $e) {
            report($e); // la réservation est payée ; searches:close supprimera les fichiers
        }

        return $reservation;
    }

    public function ensureReservable(Search $search, SearchResponse $response): void
    {
        if (! ReservationSettings::all()['enabled']) {
            throw new ApiException(403, 'reservations_disabled', "La réservation n'est pas encore disponible.");
        }
        if ($search->status === 'reserved') {
            throw new ApiException(409, 'already_reserved', 'Vous avez déjà réservé pour cette recherche.', ['reservation' => $search->reservations()->max('id')]);
        }
        if (! $search->canReserve()) {
            throw new ApiException(409, 'search_ended', 'Cette recherche est terminée. Faites une nouvelle recherche.', ['status' => $search->status]);
        }
        if ($response->kind === 'none' || $response->pharmacy->status !== 'active' || $search->reservations()->where('search_response_id', $response->id)->exists()) {
            throw new ApiException(409, 'not_reservable', 'Cette pharmacie ne peut pas mettre vos produits de côté. Choisissez une autre réponse.');
        }
    }

    public function confirm(PharmacyUser $member, Reservation $reservation): void
    {
        $member->pharmacy->ensureActive();
        $this->change($reservation, 'to_confirm', function () use ($member, $reservation) {
            $reservation->update(['status' => 'to_pickup', 'confirmed_at' => now()]);
            $member->log('Mise de côté confirmée', target: $reservation->pickup_code, details: Journal::reservation($reservation));
            $reservation->client->inform(NotificationType::ReservationConfirmed, 'Produits mis de côté', "{$member->pharmacy->name} garde vos produits. Code de retrait : {$reservation->pickup_code}.", $this->link($reservation) + ['expires_at' => $reservation->expires_at->toIso8601String()]);
        });
    }

    /** Le frais est recrédité et le patient peut réserver une autre réponse. */
    public function refuse(PharmacyUser $member, Reservation $reservation, string $reason): void
    {
        $this->change($reservation, 'to_confirm', function () use ($member, $reservation, $reason) {
            $reservation->update(['status' => 'refused', 'refused_at' => now(), 'refusal_reason' => $reason]);
            $member->log('Mise de côté refusée', target: $reservation->pickup_code, details: Journal::reservation($reservation).' · '.$reason);
            $this->refund($reservation);
            $reservation->client->inform(NotificationType::ReservationRefused, 'Réservation refusée', "{$member->pharmacy->name} : {$reason}".$this->refundText($reservation), $this->link($reservation));
        });
    }

    /** Réservation à remettre, retrouvée par le code saisi ou par le contenu du QR code. */
    public function findForPickup(PharmacyUser $member, string $code): Reservation
    {
        $raw = preg_replace('/[^A-Z0-9]/', '', preg_replace('/^RAPIDPHARMA-RETRAIT-/', '', strtoupper(trim($code))));
        $reservation = $member->pharmacy->reservations()->where('pickup_code', SearchCodeService::normalize($raw))->first()
            ?? throw new ApiException(404, 'pickup_code_unknown', 'Code de retrait inconnu. Vérifiez avec le patient.');
        $this->expire($reservation);
        $this->ensureStatus($reservation, 'to_pickup');

        return $reservation;
    }

    public function pickup(PharmacyUser $member, string $code, string $counterPayment): Reservation
    {
        $reservation = $this->findForPickup($member, $code);
        $this->change($reservation, 'to_pickup', function () use ($member, $reservation, $counterPayment) {
            $reservation->update(['status' => 'picked', 'picked_at' => now(), 'picked_by' => $member->id, 'counter_payment' => $counterPayment, 'prescription_checked' => true]);
            $member->log('Retrait validé', target: $reservation->pickup_code, details: $reservation->pickup_code.' · encaissé '.Journal::fcfa($reservation->total_counter).' '.Journal::PAYMENTS[$counterPayment]);
            $reservation->client->inform(NotificationType::ReservationPicked, 'Produits retirés', "Donnez votre avis sur {$member->pharmacy->name}.", $this->link($reservation));
        });

        return $reservation;
    }

    /** Fin du délai. Le frais reste dû (RG-54), sauf si la pharmacie n'a jamais confirmé : rien n'a été mis de côté. */
    public function expire(Reservation $reservation): void
    {
        if (! $reservation->isActive() || $reservation->expires_at->isFuture()) {
            return;
        }

        DB::transaction(function () use ($reservation) {
            $this->lock($reservation);
            if (! $reservation->isActive()) {
                return;
            }
            $confirmed = $reservation->status === 'to_pickup';
            $reservation->update(['status' => 'expired']);
            if (! $confirmed) {
                $this->refund($reservation);
            }
            $reservation->client->inform(NotificationType::ReservationExpired, 'Réservation annulée', $confirmed
                ? 'Délai de retrait dépassé. Les frais de réservation ne sont pas remboursés.'
                : "{$reservation->pharmacy->name} n'a pas confirmé la mise de côté.".$this->refundText($reservation), $this->link($reservation));
            $reservation->pharmacy->informTeam('retrait', NotificationType::ReservationExpired, $confirmed ? 'Produits non retirés' : 'Mise de côté expirée', $confirmed
                ? "Le patient n'est pas venu (code {$reservation->pickup_code}). Vous pouvez remettre les produits en rayon."
                : "Elle n'a pas été confirmée à temps : la demande du patient est annulée.", ['reservation' => $reservation->id]);
        });
    }

    /** Rappel au patient une heure avant la fin du délai de retrait, une seule fois par mise de côté. */
    public function remindPickups(): void
    {
        Reservation::with(['client', 'pharmacy', 'search'])->where('status', 'to_pickup')
            ->whereBetween('expires_at', [now(), now()->addHour()])->lazyById()->each(function (Reservation $reservation) {
                try {
                    $reservation->client->inform(NotificationType::ReservationReminder, 'Plus qu\'une heure pour retirer vos produits',
                        "{$reservation->pharmacy->name} les garde jusqu'à {$reservation->expires_at->format('H:i')}. Code de retrait : {$reservation->pickup_code}.",
                        $this->link($reservation) + ['expires_at' => $reservation->expires_at->toIso8601String()], "reservation.reminder.{$reservation->id}");
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    public function expireOverdue(Builder $reservations): void
    {
        $reservations->with(['search', 'client', 'pharmacy', 'payment'])->whereIn('status', Reservation::ACTIVE)->where('expires_at', '<=', now())->lazyById()->each(function (Reservation $reservation) {
            try {
                $this->expire($reservation);
            } catch (Throwable $e) {
                report($e); // les autres réservations doivent expirer quand même
            }
        });
    }

    private function change(Reservation $reservation, string $from, callable $write): void
    {
        $this->expire($reservation);

        DB::transaction(function () use ($reservation, $from, $write) {
            $this->lock($reservation);
            $this->ensureStatus($reservation, $from);
            $write();
        });
    }

    private function ensureStatus(Reservation $reservation, string $expected): void
    {
        if ($reservation->status === $expected) {
            return;
        }

        throw new ApiException(409, 'reservation_'.$reservation->status, match ($reservation->status) {
            'to_confirm' => "Confirmez d'abord la mise de côté.",
            'to_pickup' => 'Cette mise de côté est déjà confirmée.',
            'picked' => 'Ces produits ont déjà été retirés.',
            'refused' => 'Cette mise de côté a été refusée.',
            'expired' => 'Le délai de retrait est dépassé.',
        }, ['reservation' => $reservation->id]);
    }

    private function refund(Reservation $reservation): void
    {
        $reservation->payment->update(['status' => 'refunded']);
        $this->wallet->credit($reservation->client, $reservation->fee, 'recredit', $reservation->payment->ref);
        $reservation->search->update(['status' => 'answered']); // une autre réponse peut être réservée
    }

    private function refundText(Reservation $reservation): string
    {
        return $reservation->fee > 0 ? " {$reservation->fee} FCFA ont été recrédités sur votre porte-monnaie." : '';
    }

    private function link(Reservation $reservation): array
    {
        return ['reservation' => $reservation->id, 'search' => $reservation->search->ref];
    }

    private function lock(Reservation $reservation): void
    {
        $this->searches->lock($reservation->search);
        $reservation->setRawAttributes(Reservation::lockForUpdate()->findOrFail($reservation->id)->getAttributes(), true);
    }

    /** RX7 K49 : toujours un R en tête, pour le distinguer d'un code de recherche. */
    private function pickupCode(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $raw = 'R';
            for ($i = 0; $i < 5; $i++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = SearchCodeService::normalize($raw);
            if (! Reservation::where('pickup_code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('Aucun code de retrait libre.');
    }
}
