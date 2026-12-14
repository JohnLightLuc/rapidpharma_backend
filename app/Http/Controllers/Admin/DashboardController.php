<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Article;
use App\Models\CabinetItem;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\ContactMessage;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Payment;
use App\Models\Pharmacy;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Support\Plans;
use App\Support\SearchSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Accueil du back office. Les chiffres portent sur une période (aujourd'hui, 7 jours, mois en cours, 30 jours)
 * comparée à la période de même durée qui la précède. Les alertes et les dernières recherches suivent les modules du rôle.
 */
class DashboardController extends Controller
{
    public const PERIODS = ['jour', '7j', 'mois', '30j'];

    public function __invoke(Request $request): JsonResponse
    {
        $admin = $request->user();
        $period = $request->validate(['period' => ['nullable', 'in:'.implode(',', self::PERIODS)]])['period'] ?? '7j';
        [$from, $to] = $this->range($period);
        $prevFrom = $from->subSeconds((int) $from->diffInSeconds($to));
        $today = today();
        $week = Search::where('created_at', '>=', now()->subDays(7));
        $total = (clone $week)->count();

        return response()->json(['data' => [
            'figures' => [
                'searches_today' => Search::where('created_at', '>=', $today)->count(),
                'answer_rate_7d' => $total ? (int) round((clone $week)->has('responses')->count() / $total * 100) : null,
                'reservations_today' => Reservation::where('created_at', '>=', $today)->count(),
                'active_pharmacies' => Pharmacy::where('status', 'active')->count(),
                'clients' => Client::whereNull('anonymized_at')->count(),
            ],
            'period' => ['key' => $period, 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'kpis' => $this->kpis($from, $to, $prevFrom),
            'series' => $this->series($period, $from, $to),
            'zones' => $this->zones($from, $to),
            'revenue' => $this->revenue($from, $to),
            'relances' => $admin->canRead('pharmas') ? $this->relances() : null,
            'alerts' => self::alertsFor($admin),
            'latest_searches' => $admin->canRead('searches')
                ? Search::with('client')->latest('id')->limit(8)->get()->map(fn (Search $s) => [
                    'ref' => $s->ref,
                    'client' => $s->client->anonymized_at ? 'Compte supprimé' : trim($s->client->prenoms.' '.$s->client->nom),
                    'mode' => $s->mode,
                    'zone' => $s->zone_label,
                    'status' => $s->status,
                    'created_at' => $s->created_at->toIso8601String(),
                ])
                : null,
        ]]);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} Début inclus, fin exclue. */
    private function range(string $period): array
    {
        $now = CarbonImmutable::now();

        return match ($period) {
            'jour' => [$now->startOfDay(), $now->startOfDay()->addDay()],
            'mois' => [$now->startOfMonth(), $now->startOfDay()->addDay()],
            '30j' => [$now->startOfDay()->subDays(29), $now->startOfDay()->addDay()],
            default => [$now->startOfDay()->subDays(6), $now->startOfDay()->addDay()],
        };
    }

    private function kpis(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom): array
    {
        $codes = fn ($a, $b) => SearchCode::where('issued_at', '>=', $a)->where('issued_at', '<', $b)->count();
        $searches = fn ($a, $b) => Search::where('created_at', '>=', $a)->where('created_at', '<', $b);
        $rate = function ($a, $b) use ($searches) {
            $n = $searches($a, $b)->count();

            return $n ? (int) round($searches($a, $b)->has('responses')->count() / $n * 100) : null;
        };
        $clients = Client::whereNull('anonymized_at')->count();
        $subscribers = Subscription::where('status', 'active')->whereDate('ends_at', '>=', today())->distinct('client_id')->count('client_id');

        return [
            'codes' => $codes($from, $to),
            'codes_prev' => $codes($prevFrom, $from),
            'searches' => $searches($from, $to)->count(),
            'searches_prev' => $searches($prevFrom, $from)->count(),
            'answer_rate' => $rate($from, $to),
            'answer_rate_prev' => $rate($prevFrom, $from),
            'median_seconds' => $this->medianFirstAnswer($from, $to),
            'median_seconds_prev' => $this->medianFirstAnswer($prevFrom, $from),
            'clients' => $clients,
            'new_clients' => Client::whereNull('anonymized_at')->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'subscribers' => $subscribers,
            'revenue' => array_sum(array_column($this->revenue($from, $to), 'amount')),
            'revenue_prev' => array_sum(array_column($this->revenue($prevFrom, $from), 'amount')),
        ];
    }

    /** Délai médian de la première réponse reçue par une recherche, en secondes. */
    private function medianFirstAnswer(CarbonImmutable $from, CarbonImmutable $to): ?int
    {
        return $this->median(SearchResponse::query()
            ->whereHas('search', fn ($q) => $q->where('created_at', '>=', $from)->where('created_at', '<', $to))
            ->selectRaw('search_id, MIN(answer_seconds) AS first')->groupBy('search_id')->pluck('first'));
    }

    /** Recherches diffusées par jour (par heure pour « aujourd'hui »), et celles restées sans réponse. */
    private function series(string $period, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $hourly = $period === 'jour';
        $rows = Search::where('created_at', '>=', $from)->where('created_at', '<', $to)->withCount('responses')->get(['id', 'created_at']);
        $buckets = $rows->groupBy(fn (Search $s) => $hourly ? $s->created_at->format('G') : $s->created_at->toDateString());
        $points = [];
        $last = $hourly ? (int) now()->format('G') : null;
        for ($at = $from; $at < $to; $at = $hourly ? $at->addHour() : $at->addDay()) {
            if ($hourly && (int) $at->format('G') > $last) {
                break;
            }
            $key = $hourly ? $at->format('G') : $at->toDateString();
            $group = $buckets->get($key, collect());
            $points[] = ['at' => $at->toIso8601String(), 'total' => $group->count(), 'unanswered' => $group->where('responses_count', 0)->count()];
        }

        return $points;
    }

    /** Taux et délais de réponse par quartier des officines sollicitées. */
    private function zones(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dispatches = SearchDispatch::with('pharmacy:id,quartier,commune')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->get(['id', 'search_id', 'pharmacy_id', 'state']);
        $delays = SearchResponse::whereIn('search_id', $dispatches->pluck('search_id')->unique())
            ->get(['search_id', 'pharmacy_id', 'answer_seconds'])->keyBy(fn ($r) => $r->search_id.'-'.$r->pharmacy_id);

        return $dispatches->groupBy(fn (SearchDispatch $d) => $d->pharmacy->quartier ?: $d->pharmacy->commune)
            ->map(function (Collection $group, string $zone) use ($delays) {
                $requests = $group->pluck('search_id')->unique()->count();
                $answered = $group->where('state', 'answered')->pluck('search_id')->unique()->count();
                $times = $group->map(fn ($d) => $delays->get($d->search_id.'-'.$d->pharmacy_id)?->answer_seconds)->filter();

                return [
                    'name' => $zone,
                    'requests' => $requests,
                    'answered' => $answered,
                    'rate' => $requests ? (int) round($answered / $requests * 100) : null,
                    'median_seconds' => $this->median($times),
                    'pharmacies' => $group->pluck('pharmacy_id')->unique()->count(),
                ];
            })
            ->sortByDesc('requests')->take(8)->values()->all();
    }

    /** Recettes de la période : abonnements par formule, recherches payées à l'usage, frais de réservation. */
    private function revenue(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $paid = Payment::where('status', 'success')->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
        $plans = (clone $paid)->where('purpose', 'subscription')->selectRaw('plan, SUM(amount) AS amount, COUNT(*) AS n')->groupBy('plan')->get()->keyBy('plan');
        $searches = WalletTransaction::where('type', 'search')->where('created_at', '>=', $from)->where('created_at', '<', $to);
        $recredits = (int) WalletTransaction::where('type', 'recredit')->where('created_at', '>=', $from)->where('created_at', '<', $to)->sum('amount');
        $fees = (clone $paid)->where('purpose', 'reservation_fee');

        $lines = [];
        foreach (Plans::all() as $plan => $p) {
            $lines[] = ['key' => $plan, 'label' => 'Abonnements '.mb_strtolower($p['label']).'s', 'amount' => (int) ($plans[$plan]->amount ?? 0), 'count' => (int) ($plans[$plan]->n ?? 0)];
        }
        $lines[] = ['key' => 'searches', 'label' => 'Recherches à l’usage', 'amount' => max(0, -(int) (clone $searches)->sum('amount') - $recredits), 'count' => (clone $searches)->count()];
        $feeTotal = (int) (clone $fees)->sum('amount');
        if ($feeTotal > 0) {
            $lines[] = ['key' => 'reservation_fees', 'label' => 'Frais de réservation', 'amount' => $feeTotal, 'count' => (clone $fees)->count()];
        }

        return $lines;
    }

    /** Officines actives qui laissent plusieurs requêtes de suite sans réponse. */
    private function relances(): array
    {
        $threshold = SearchSettings::get('unanswered_alert_after');

        return [
            'threshold' => $threshold,
            'items' => Pharmacy::where('status', 'active')->where('unanswered_streak', '>=', $threshold)
                ->orderByDesc('unanswered_streak')->limit(6)->get(['code', 'name', 'unanswered_streak'])
                ->map(fn (Pharmacy $p) => ['code' => $p->code, 'name' => $p->name, 'streak' => $p->unanswered_streak])->all(),
        ];
    }

    /** Points à traiter que l'administrateur peut voir, avec leur nombre. Repris par la synthèse quotidienne. */
    public static function alertsFor(Admin $admin): Collection
    {
        return collect(self::alerts())->filter(fn (array $a) => $admin->canRead($a['module']))
            ->map(fn (array $a) => ['key' => $a['key'], 'label' => $a['label'], 'count' => ($a['count'])(), 'hint' => isset($a['hint']) ? ($a['hint'])() : null])
            ->values();
    }

    private static function alerts(): array
    {
        $nextMonth = now()->addMonthNoOverflow()->format('Y-m');
        $day = fn ($date) => $date ? 'Plus ancien : '.$date->locale('fr')->isoFormat('D MMM') : null;

        return [
            ['key' => 'applications', 'module' => 'kyc', 'label' => 'Inscriptions à valider',
                'count' => fn () => Pharmacy::whereIn('status', ['pending', 'more'])->count(),
                'hint' => fn () => $day(Pharmacy::whereIn('status', ['pending', 'more'])->oldest()->first()?->created_at)],
            ['key' => 'garde', 'module' => 'garde', 'label' => 'Planning de garde du mois prochain non publié',
                'count' => fn () => now()->day >= 20 && ! GardePlanning::where('month', $nextMonth)->where('status', 'published')->exists() ? 1 : 0,
                'hint' => fn () => now()->addMonthNoOverflow()->locale('fr')->isoFormat('MMMM YYYY')],
            ['key' => 'tickets', 'module' => 'tickets', 'label' => 'Tickets non assignés',
                'count' => fn () => Ticket::whereNull('assigned_to')->whereNotIn('status', ['solved', 'closed'])->count(),
                'hint' => fn () => ($n = Ticket::whereNotIn('status', ['solved', 'closed'])->where('category', 'recredit')->count()) ? "Dont {$n} demande".($n > 1 ? 's' : '').' de recrédit' : null],
            ['key' => 'contact_messages', 'module' => 'tickets', 'label' => 'Messages du site non traités', 'count' => fn () => ContactMessage::where('status', 'new')->count()],
            ['key' => 'organismes', 'module' => 'orgs', 'label' => 'Organismes à valider',
                'count' => fn () => Organisme::whereIn('status', ['new', 'dup'])->count(),
                'hint' => fn () => ($n = Organisme::where('status', 'dup')->count()) ? "Dont {$n} doublon".($n > 1 ? 's' : '').' probable'.($n > 1 ? 's' : '') : null],
            ['key' => 'boxes', 'module' => 'boxes', 'label' => 'Box à vider', 'count' => fn () => CollectionBox::where('status', 'active')->get()->filter->needsEmptying()->count()],
            ['key' => 'cabinet', 'module' => 'sante', 'label' => 'Médicaments périmés dans les boîtes à pharmacie',
                'count' => fn () => CabinetItem::whereNotNull('expires_on')->whereDate('expires_on', '<', today())->count(),
                'hint' => fn () => 'Alertes de retrait à envoyer'],
            ['key' => 'articles', 'module' => 'content', 'label' => 'Articles signalés',
                'count' => fn () => Article::where('status', 'reported')->count(),
                'hint' => fn () => ($a = Article::where('status', 'reported')->with('pharmacy:id,name')->orderByDesc('reports')->first()) ? ($a->pharmacy->name ?? '').' · '.$a->reports.' signalement'.($a->reports > 1 ? 's' : '') : null],
            ['key' => 'searches', 'module' => 'searches', 'label' => 'Recherches sans réponse', 'count' => fn () => Search::where('status', 'no_answer')->count()],
            ['key' => 'pharmacies', 'module' => 'pharmas', 'label' => 'Pharmacies sans réponse répétées', 'count' => fn () => Pharmacy::where('status', 'active')->where('unanswered_streak', '>=', SearchSettings::get('unanswered_alert_after'))->count()],
        ];
    }

    private function median(Collection $values): ?int
    {
        $sorted = $values->map(fn ($v) => (int) $v)->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return null;
        }

        return $n % 2 ? $sorted[intdiv($n, 2)] : (int) round(($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2);
    }
}
