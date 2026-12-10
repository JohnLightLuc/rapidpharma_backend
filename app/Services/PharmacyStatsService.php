<?php

namespace App\Services;

use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Reservation;
use App\Models\SearchCode;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Écrans « Accueil » et « Activité » de la pharmacie. */
class PharmacyStatsService
{
    public const PERIODS = ['day', 'week', 'month'];

    /** Jours couverts par chaque période, aujourd'hui compris. */
    private const DAYS = ['day' => 1, 'week' => 7, 'month' => 30];

    /** Chiffres de la période, comparés à la période précédente de même durée. */
    public function activity(Pharmacy $pharmacy, string $period): array
    {
        $now = CarbonImmutable::now();
        $from = $now->startOfDay()->subDays(self::DAYS[$period] - 1);
        $shift = self::DAYS[$period];
        $current = $this->figures($pharmacy, $from, $now);
        $previous = $this->figures($pharmacy, $from->subDays($shift), $now->subDays($shift));

        return [
            'period' => $period,
            'from' => $from->toIso8601String(),
            'to' => $now->toIso8601String(),
            'figures' => $current,
            'changes' => collect($current)->map(fn ($value, $key) => $this->change($value, $previous[$key]))->all(),
            'chart' => $this->chart($pharmacy, $period, $from, $now),
        ];
    }

    /** Accueil : chiffres du jour et ce qui attend l'équipe, selon les droits du membre. */
    public function dashboard(PharmacyUser $member): array
    {
        $pharmacy = $member->pharmacy;
        $now = CarbonImmutable::now();
        $today = $this->figures($pharmacy, $now->startOfDay(), $now);
        $box = $member->hasRight('box') ? $pharmacy->box : null;

        return [
            'today' => array_intersect_key($today, array_flip(['codes', 'requests', 'answer_seconds'])),
            'requests' => $member->hasRight('reply') ? $pharmacy->dispatches()->open()->whereHas('search', fn ($search) => $search->whereNull('ended_at'))->count() : null,
            'reservations' => $member->hasRight('retrait') ? [
                'to_confirm' => $pharmacy->reservations()->where('status', 'to_confirm')->count(),
                'to_pickup' => $pharmacy->reservations()->where('status', 'to_pickup')->count(),
            ] : null,
            'conversations' => $member->hasRight('chat') ? [
                'open' => $pharmacy->conversations()->where('status', 'open')->count(),
                'unread' => (int) $pharmacy->conversations()->sum('unread_pharmacy'),
            ] : null,
            'box' => $box ? ['fill_percent' => $box->fillPercent(), 'alert' => $box->needsEmptying()] : null,
        ];
    }

    /** @return array<string, int|null> */
    private function figures(Pharmacy $pharmacy, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $between = fn (Builder $query, string $column = 'created_at') => $query->where('pharmacy_id', $pharmacy->id)->whereBetween($column, [$from, $to]);
        $responses = $between(SearchResponse::query());
        $requests = $between(SearchDispatch::query())->count();
        $answered = (clone $responses)->count();
        $average = (clone $responses)->avg('answer_seconds');
        $earned = fn (Builder $query) => $query->where(fn ($status) => $status->where('status', 'picked')->orWhere(fn ($kept) => $kept->where('status', 'expired')->whereNotNull('confirmed_at')));

        return [
            'codes' => $between(SearchCode::query(), 'issued_at')->count(),
            'requests' => $requests,
            'responses' => $answered,
            'responses_all' => (clone $responses)->where('kind', 'all')->count(),
            'response_rate' => $requests ? (int) round(min($answered, $requests) / $requests * 100) : null, // en %
            'answer_seconds' => $average === null ? null : (int) round($average),
            'reservations' => $between(Reservation::query(), 'paid_at')->count(), // patients orientés vers la pharmacie
            'pickups' => $between(Reservation::query(), 'picked_at')->where('status', 'picked')->count(),
            'fees' => (int) $earned($between(Reservation::query(), 'paid_at'))->sum('fee_pharmacy'), // part des frais de réservation, en FCFA
        ];
    }

    /** Requêtes reçues : par tranche de 2 h pour la journée, par jour sinon. */
    private function chart(Pharmacy $pharmacy, string $period, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $times = SearchDispatch::where('pharmacy_id', $pharmacy->id)->whereBetween('created_at', [$from, $to])->pluck('created_at');

        if ($period === 'day') {
            $bars = array_fill(0, 12, 0);
            foreach ($times as $time) {
                $bars[intdiv($time->hour, 2)]++;
            }

            return array_map(fn (int $slot) => ['label' => ($slot * 2).'h', 'from' => $from->addHours($slot * 2)->toIso8601String(), 'value' => $bars[$slot]], array_keys($bars));
        }

        $bars = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $bars[$day->toDateString()] = 0;
        }
        foreach ($times as $time) {
            $bars[$time->toDateString()]++;
        }

        return array_map(fn (string $date, int $value) => ['label' => $date, 'from' => $date, 'value' => $value], array_keys($bars), $bars);
    }

    /** Évolution en %, null sans point de comparaison. */
    private function change(?int $value, ?int $before): ?int
    {
        return $value === null || ! $before ? null : (int) round(($value - $before) / $before * 100);
    }
}
