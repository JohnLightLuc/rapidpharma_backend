<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use App\Notifications\NotificationType;
use App\Services\SearchService;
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

        $page = Search::with('client', 'code.pharmacy:id,code,name')->withCount('dispatches', 'responses')
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('ref', 'like', $like)->orWhereHas('client', fn ($c) => $c->whereAny(['public_id', 'phone'], 'like', $like))))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['pharmacy'] ?? null, fn ($q, $code) => $q->whereHas('dispatches.pharmacy', fn ($p) => $p->where('code', $code)))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<', now()->parse($d)->addDay()))
            ->latest('id')->paginate(30)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Search $s) => $this->card($s) + ['pharmacies' => $s->dispatches_count, 'responses' => $s->responses_count]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Search $search): JsonResponse
    {
        $search->load(['client', 'organisme', 'code.pharmacy:id,code,name', 'dispatches.pharmacy:id,code,name', 'responses.pharmacy:id,code,name', 'reservations.pharmacy:id,code,name']);
        $responses = $search->responses->keyBy('pharmacy_id');

        return response()->json(['data' => $this->card($search) + [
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
