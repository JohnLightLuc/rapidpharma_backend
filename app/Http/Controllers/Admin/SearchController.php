<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use App\Models\WalletTransaction;
use App\Notifications\NotificationType;
use App\Services\SearchService;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Recherches des patients (module `searches`). L'ordonnance et le bon ne sont pas montrés. */
class SearchController extends Controller
{
    public function __construct(private SearchService $searches) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:diffusing,answered,reserved,stopped,no_answer,recredited'],
            'pharmacy' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $like = isset($data['q']) ? '%'.addcslashes(str_replace(' ', '', $data['q']), '%_\\').'%' : null;

        $page = Search::with('client', 'code.pharmacy:id,code,name')->withCount('dispatches', 'responses')->withMin('responses', 'answer_seconds')
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('ref', 'like', $like)->orWhereHas('client', fn ($c) => $c->whereAny(['public_id', 'phone'], 'like', $like))))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['pharmacy'] ?? null, fn ($q, $code) => $q->whereHas('dispatches.pharmacy', fn ($p) => $p->where('code', $code)))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()))
            ->latest('id')->paginate(30)->withQueryString();

        $week = now()->subDays(7);
        $recent = Search::where('created_at', '>=', $week);
        $codes = SearchCode::where('issued_at', '>=', $week);
        $dispatched = SearchDispatch::where('created_at', '>=', $week)->count();
        $times = SearchResponse::where('created_at', '>=', $week)->orderBy('answer_seconds')->pluck('answer_seconds');
        $recredited = WalletTransaction::where('type', 'recredit')->where('reference', 'like', 'RQ-%')->where('created_at', '>=', $week);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Search $s) => $this->card($s) + [
                'pharmacies' => $s->dispatches_count, 'responses' => $s->responses_count,
                'first_answer_seconds' => $s->responses_min_answer_seconds === null ? null : (int) $s->responses_min_answer_seconds,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => Search::groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'),
            // 7 derniers jours.
            'summary' => [
                'searches' => (clone $recent)->count(),
                'codes' => (clone $codes)->count(),
                'codes_used' => (clone $codes)->whereNotNull('used_at')->count(),
                'answer_rate' => $dispatched ? (int) round($times->count() / $dispatched * 100) : null,
                'median_answer_seconds' => $times->isEmpty() ? null : (int) $times[intdiv($times->count(), 2)],
                'recredited' => (clone $recredited)->count(),
                'recredited_amount' => (int) (clone $recredited)->sum('amount'),
                'close_minutes' => SearchSettings::get('response_timeout'),
            ],
        ]);
    }

    public function show(Search $search): JsonResponse
    {
        $search->load(['client', 'organisme', 'code.pharmacy:id,code,name', 'dispatches.pharmacy:id,code,name', 'responses.pharmacy:id,code,name', 'reservations.pharmacy:id,code,name']);
        $responses = $search->responses->keyBy('pharmacy_id');

        return response()->json(['data' => $this->card($search) + [
            'client_detail' => $search->client->anonymized_at ? null : [
                'phone' => $search->client->phone,
                'plan' => $search->client->activeSubscription()?->plan,
                'searches' => $search->client->searches()->count(),
            ],
            'code' => ['code' => $search->code->code, 'issued_at' => $search->code->issued_at->toIso8601String()],
            'first_answer_at' => $search->responses->min('created_at')?->toIso8601String(),
            'products' => $search->products,
            'has_media' => $search->media_path !== null,
            'media_purged_at' => $search->media_purged_at?->toIso8601String(),
            'radius_km' => (float) $search->radius_km,
            'coverage' => $search->with_coverage ? ['kind' => $search->coverage_kind, 'organisme' => $search->organisme?->name, 'voucher_number' => $search->voucher_number] : null,
            'closes_at' => $search->closes_at?->toIso8601String(),
            'ended_at' => $search->ended_at?->toIso8601String(),
            'stop_reason' => $search->stop_reason,
            'products_found' => $search->products_found,
            'can_recredit' => $this->recreditable($search),
            'pharmacies' => $search->dispatches->sortBy('distance_km')->values()->map(fn (SearchDispatch $d) => [
                'code' => $d->pharmacy->code,
                'name' => $d->pharmacy->name,
                'distance_km' => (float) $d->distance_km,
                'state' => $d->state,
                'seen_at' => $d->seen_at?->toIso8601String(),
                'response' => ($r = $responses[$d->pharmacy_id] ?? null) ? $this->response($r) : null,
            ]),
            'reservations' => $search->reservations->map(fn (Reservation $r) => [
                'pharmacy' => $r->pharmacy->name,
                'status' => $r->status,
                'created_at' => $r->created_at->toIso8601String(),
            ]),
        ]]);
    }

    /** Clôture anticipée : les officines silencieuses sont comptées sans réponse ; sans aucune réponse, le patient est recrédité. */
    public function close(Request $request, Search $search): JsonResponse
    {
        if ($search->ended_at) {
            throw new ApiException(409, 'search_ended', 'Cette recherche est déjà clôturée.');
        }
        $search->update(['closes_at' => now()]);
        $this->searches->close($search->loadMissing('client', 'code'));
        $request->user()->audit('Recherche clôturée', $search->ref);

        return $this->show($search->refresh());
    }

    public function recredit(Request $request, Search $search): JsonResponse
    {
        $this->searches->close($search->loadMissing('client', 'code'));
        DB::transaction(fn () => $this->searches->recreditByAdmin($search, $request->user()));
        $search->client->inform(NotificationType::SearchRecredited, 'Recherche recréditée', "{$search->cost} FCFA ont été recrédités sur votre porte-monnaie.", ['search' => $search->ref]);

        return $this->show($search->refresh());
    }

    private function card(Search $s): array
    {
        return [
            'ref' => $s->ref,
            'client' => ['id' => $s->client->public_id, 'name' => $s->client->anonymized_at ? 'Compte supprimé' : trim($s->client->prenoms.' '.$s->client->nom)],
            'issuer' => $s->code->pharmacy?->only('code', 'name'),
            'mode' => $s->mode,
            'zone' => $s->zone_label,
            'status' => $s->status,
            'cost' => $s->cost,
            'created_at' => $s->created_at->toIso8601String(),
        ];
    }

    private function response(SearchResponse $r): array
    {
        return ['kind' => $r->kind, 'lines' => $r->lines, 'answer_seconds' => $r->answer_seconds, 'created_at' => $r->created_at->toIso8601String()];
    }

    /** Même règle que recreditByAdmin, pour afficher ou non le bouton. */
    private function recreditable(Search $s): bool
    {
        return $s->cost > 0 && $s->ended_at !== null && $s->status === 'answered' && $s->responses->every(fn (SearchResponse $r) => $r->kind === 'none');
    }
}
