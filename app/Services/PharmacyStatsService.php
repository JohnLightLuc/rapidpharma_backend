<?php

namespace App\Services;

use App\Models\Article;
use App\Models\ConversationMessage;
use App\Models\Pharmacy;
use App\Models\PharmacyActivity;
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
            'members' => $this->members($pharmacy, $from, $now),
        ];
    }

    /** Part de chaque membre sur la période ; les membres retirés n'apparaissent plus. */
    private function members(Pharmacy $pharmacy, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $count = fn (Builder $query, string $user, string $column = 'created_at') => $query->where('pharmacy_id', $pharmacy->id)->whereBetween($column, [$from, $to])
            ->whereNotNull($user)->groupBy($user)->selectRaw("{$user} as member, count(*) as total")->pluck('total', 'member');
        $codes = $count(SearchCode::query(), 'issued_by', 'issued_at');
        $responses = $count(SearchResponse::query(), 'pharmacy_user_id');
        $delays = SearchResponse::where('pharmacy_id', $pharmacy->id)->whereBetween('created_at', [$from, $to])->whereNotNull('pharmacy_user_id')
            ->groupBy('pharmacy_user_id')->selectRaw('pharmacy_user_id as member, avg(answer_seconds) as delay')->pluck('delay', 'member');
        $pickups = $count(Reservation::query()->where('status', 'picked'), 'picked_by', 'picked_at');
        $messages = ConversationMessage::query()->whereHas('conversation', fn ($conversation) => $conversation->where('pharmacy_id', $pharmacy->id))
            ->where('from', 'pharmacy')->whereBetween('created_at', [$from, $to])->whereNotNull('pharmacy_user_id')
            ->groupBy('pharmacy_user_id')->selectRaw('pharmacy_user_id as member, count(*) as total')->pluck('total', 'member');
        $articles = $count(Article::query()->whereNotNull('published_at'), 'pharmacy_user_id', 'published_at');
        $last = PharmacyActivity::where('pharmacy_id', $pharmacy->id)->groupBy('pharmacy_user_id')->selectRaw('pharmacy_user_id as member, max(created_at) as at')->pluck('at', 'member');

        return $pharmacy->users()->orderByRaw("role = 'titulaire' desc")->orderBy('name')->get()->map(fn (PharmacyUser $member) => [
            'id' => $member->id,
            'name' => $member->name,
            'role' => $member->role,
            'job_title' => $member->job_title,
            'active' => $member->active,
            'codes' => (int) ($codes[$member->id] ?? 0),
            'responses' => (int) ($responses[$member->id] ?? 0),
            'answer_seconds' => isset($delays[$member->id]) ? (int) round($delays[$member->id]) : null,
            'pickups' => (int) ($pickups[$member->id] ?? 0),
            'messages' => (int) ($messages[$member->id] ?? 0),
            'articles' => (int) ($articles[$member->id] ?? 0),
            'last_action_at' => isset($last[$member->id]) ? CarbonImmutable::parse($last[$member->id])->toIso8601String() : null,
        ])->all();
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
    /**
     * Requêtes reçues par tranche (2 h sur une journée, sinon par jour), avec le détail affiché au survol :
     * réponses par type, délai moyen et codes remis.
     */
    private function chart(Pharmacy $pharmacy, string $period, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $slot = $period === 'day' ? fn ($time) => intdiv($time->hour, 2) : fn ($time) => $time->toDateString();
        $bars = [];
        if ($period === 'day') {
            foreach (range(0, 11) as $i) {
                $bars[$i] = ['label' => ($i * 2).'h', 'from' => $from->addHours($i * 2)->toIso8601String()];
            }
        } else {
            for ($day = $from; $day <= $to; $day = $day->addDay()) {
                $bars[$day->toDateString()] = ['label' => $day->toDateString(), 'from' => $day->toDateString()];
            }
        }
        $bars = array_map(fn (array $bar) => $bar + ['value' => 0, 'answered' => 0, 'all' => 0, 'partial' => 0, 'none' => 0, 'answer_seconds' => null, 'codes' => 0], $bars);

        foreach (SearchDispatch::where('pharmacy_id', $pharmacy->id)->whereBetween('created_at', [$from, $to])->pluck('created_at') as $time) {
            $bars[$slot($time)]['value']++;
        }
        $delays = [];
        foreach (SearchResponse::where('pharmacy_id', $pharmacy->id)->whereBetween('created_at', [$from, $to])->get(['created_at', 'kind', 'answer_seconds']) as $response) {
            $key = $slot($response->created_at);
            $bars[$key]['answered']++;
            $bars[$key][$response->kind]++;
            $delays[$key][] = $response->answer_seconds;
        }
        foreach ($delays as $key => $list) {
            $bars[$key]['answer_seconds'] = (int) round(array_sum($list) / count($list));
        }
        foreach (SearchCode::where('pharmacy_id', $pharmacy->id)->whereBetween('issued_at', [$from, $to])->pluck('issued_at') as $time) {
            $bars[$slot($time)]['codes']++;
        }

        return array_values($bars);
    }

    /** Évolution en %, null sans point de comparaison. */
    private function change(?int $value, ?int $before): ?int
    {
        return $value === null || ! $before ? null : (int) round(($value - $before) / $before * 100);
    }
}
